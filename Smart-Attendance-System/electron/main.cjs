const { app, BrowserWindow, ipcMain, dialog } = require("electron");
const { spawn, execFileSync } = require("child_process");
const crypto = require("crypto");
const fs = require("fs");
const http = require("http");
const net = require("net");
const path = require("path");

const API_HOST = "127.0.0.1";
const PREFERRED_API_PORT = 8000;

// English app name on purpose: it decides the .exe name, the shortcuts and
// the %APPDATA% data folder. An Arabic product name put Arabic in every
// runtime path, which broke PHP uploads (non-ASCII argv paths). The UI
// inside the window stays fully Arabic.
const APP_NAME = "Smart Attendance System";
if (app.isPackaged) {
  app.setName(APP_NAME);
  try {
    app.setPath("userData", path.join(app.getPath("appData"), APP_NAME));
  } catch {
    // productName in package.json already yields the same folder
  }
}

let backendProcess = null;
let startedBackendByUs = false;
let apiPort = PREFERRED_API_PORT;
let mainWindow = null;
let logStream = null;

function apiBaseUrl() {
  return `http://${API_HOST}:${apiPort}/api`;
}

// ---------- logging (userData/logs/main.log) ----------
function logFilePath() {
  try {
    return path.join(app.getPath("userData"), "logs", "main.log");
  } catch {
    return null;
  }
}

function log(...args) {
  const line = `[${new Date().toISOString()}] ${args
    .map((a) => (a instanceof Error ? a.stack || a.message : String(a)))
    .join(" ")}\n`;
  try {
    process.stdout.write(line);
  } catch {
    // ignore
  }
  try {
    if (!logStream) {
      const file = logFilePath();
      if (file) {
        fs.mkdirSync(path.dirname(file), { recursive: true });
        logStream = fs.createWriteStream(file, { flags: "a" });
      }
    }
    if (logStream) logStream.write(line);
  } catch {
    // logging must never crash the app
  }
}

// ---------- paths ----------
function resolveBackendDir() {
  if (process.env.ATTENDANCE_BACKEND_DIR && fs.existsSync(process.env.ATTENDANCE_BACKEND_DIR)) {
    return process.env.ATTENDANCE_BACKEND_DIR;
  }
  // Packaged build: backend ships in resources/backend (read-only install dir).
  const packagedSibling = path.resolve(process.resourcesPath || __dirname, "backend");
  if (app.isPackaged && fs.existsSync(path.join(packagedSibling, "artisan"))) {
    return packagedSibling;
  }
  const devSibling = path.resolve(__dirname, "../../attendance-system");
  if (fs.existsSync(path.join(devSibling, "artisan"))) {
    return devSibling;
  }
  if (fs.existsSync(path.join(packagedSibling, "artisan"))) {
    return packagedSibling;
  }
  return devSibling;
}

function resolvePhpBinary() {
  if (process.env.PHP_BINARY && fs.existsSync(process.env.PHP_BINARY)) {
    return process.env.PHP_BINARY;
  }
  const bundledPhp = path.resolve(process.resourcesPath || __dirname, "php", "php.exe");
  if (process.platform === "win32" && fs.existsSync(bundledPhp)) {
    return bundledPhp;
  }
  const portablePhp = "E:\\php84\\php.exe";
  if (process.platform === "win32" && fs.existsSync(portablePhp)) {
    return portablePhp;
  }
  return "php";
}

// Writable data lives in userData when packaged: the install directory may be
// read-only (Program Files) and must never hold the doctor's database.
function dataDir() {
  return path.join(app.getPath("userData"), "data");
}

// PHP temp files (uploaded sheets, PhpSpreadsheet scratch) must NOT live
// under userData: upload_tmp_dir reaches PHP as a command-line argument,
// where a non-ASCII path (e.g. an Arabic Windows username) gets mangled —
// PHP then cannot write the uploaded file and Laravel reports
// "validation.uploaded" for every sheet import. The OS temp dir is the
// standard ASCII-safe location; doctor data itself stays in userData.
function tempDir() {
  const dir = path.join(app.getPath("temp"), "smart-attendance");
  try {
    fs.mkdirSync(dir, { recursive: true });
  } catch {
    // fall back to the OS temp dir itself below if creation failed
    return app.getPath("temp");
  }
  return dir;
}

function storageDir(backendDir) {
  return app.isPackaged
    ? path.join(dataDir(), "storage")
    : path.join(backendDir, "storage");
}

// One-time migration: builds before the English rename kept data under
// %APPDATA%\نظام الحضور الجامعي. If that folder holds a real database and
// the new English folder has none yet, copy data + Local Storage over
// (copy only — the old folder is left untouched as a fallback).
function migrateLegacyArabicUserData() {
  try {
    const newDb = path.join(dataDir(), "database", "database.sqlite");
    if (fs.existsSync(newDb) && fs.statSync(newDb).size > 0) return;
    const legacyRoot = path.join(app.getPath("appData"), "نظام الحضور الجامعي");
    const legacyDb = path.join(legacyRoot, "data", "database", "database.sqlite");
    if (!fs.existsSync(legacyDb) || fs.statSync(legacyDb).size === 0) return;
    log("Migrating legacy Arabic-named userData from:", legacyRoot);
    fs.cpSync(path.join(legacyRoot, "data"), dataDir(), {
      recursive: true,
      force: true,
    });
    const legacyLocalStorage = path.join(legacyRoot, "Local Storage");
    const newLocalStorage = path.join(app.getPath("userData"), "Local Storage");
    if (fs.existsSync(legacyLocalStorage) && !fs.existsSync(newLocalStorage)) {
      fs.cpSync(legacyLocalStorage, newLocalStorage, { recursive: true });
    }
    log("Legacy userData migration done");
  } catch (err) {
    log("Legacy userData migration failed (continuing fresh):", err);
  }
}

function ensureWritableLayout(backendDir) {
  if (!app.isPackaged) return;
  migrateLegacyArabicUserData();
  const dirs = [
    dataDir(),
    path.join(dataDir(), "database"),
    path.join(dataDir(), "bootstrap-cache"),
    path.join(storageDir(backendDir), "app", "student-photos"),
    path.join(storageDir(backendDir), "app", "backups"),
    path.join(storageDir(backendDir), "app", "private"),
    path.join(storageDir(backendDir), "app", "public"),
    path.join(storageDir(backendDir), "framework", "cache", "data"),
    path.join(storageDir(backendDir), "framework", "sessions"),
    path.join(storageDir(backendDir), "framework", "views"),
    path.join(storageDir(backendDir), "logs"),
  ];
  for (const dir of dirs) fs.mkdirSync(dir, { recursive: true });

  const dbFile = path.join(dataDir(), "database", "database.sqlite");
  if (!fs.existsSync(dbFile)) fs.writeFileSync(dbFile, "");

  // Per-install APP_KEY, kept with the data (the shipped .env key is only a fallback).
  const keyFile = path.join(dataDir(), "app_key.txt");
  if (!fs.existsSync(keyFile)) {
    const key = "base64:" + crypto.randomBytes(32).toString("base64");
    fs.writeFileSync(keyFile, key, { mode: 0o600 });
    log("Generated per-install APP_KEY in userData");
  }
}

function backendEnv(backendDir) {
  const env = { ...process.env };
  if (!app.isPackaged) return env;

  const storage = storageDir(backendDir);
  env.DB_CONNECTION = "sqlite";
  env.DB_DATABASE = path.join(dataDir(), "database", "database.sqlite");
  env.LARAVEL_STORAGE_PATH = storage;
  env.VIEW_COMPILED_PATH = path.join(storage, "framework", "views");
  // Plain absolute Windows paths: bootstrap/app.php registers every drive
  // letter via addAbsoluteCachePathPrefix(), so Laravel respects these
  // userData paths instead of prefixing them with the backend dir.
  const cacheFile = (name) =>
    path.join(dataDir(), "bootstrap-cache", name);
  env.APP_SERVICES_CACHE = cacheFile("services.php");
  env.APP_PACKAGES_CACHE = cacheFile("packages.php");
  env.APP_CONFIG_CACHE = cacheFile("config.php");
  env.APP_ROUTES_CACHE = cacheFile("routes.php");
  env.APP_EVENTS_CACHE = cacheFile("events.php");
  env.APP_ENV = "production";
  env.APP_DEBUG = "false";
  env.APP_URL = `http://${API_HOST}:${apiPort}`;
  env.TMP = tempDir();
  env.TEMP = tempDir();
  try {
    const key = fs.readFileSync(path.join(dataDir(), "app_key.txt"), "utf8").trim();
    if (key) env.APP_KEY = key;
  } catch {
    // fall back to shipped .env key
  }
  return env;
}

// Explicit php.ini + absolute extension_dir: a relative extension_dir in
// php.ini is resolved against the working directory on some setups, which
// silently breaks pdo_sqlite/mbstring when cwd is the backend folder.
function phpArgs(phpBin) {
  const args = [];
  const phpDir = path.dirname(phpBin);
  const ini = path.join(phpDir, "php.ini");
  const extDir = path.join(phpDir, "ext");
  if (path.isAbsolute(phpBin) && fs.existsSync(ini)) {
    args.push("-c", ini);
  }
  if (path.isAbsolute(phpBin) && fs.existsSync(extDir)) {
    args.push("-d", `extension_dir=${extDir}`);
  }
  if (app.isPackaged) {
    args.push("-d", `upload_tmp_dir=${tempDir()}`);
    args.push("-d", `sys_temp_dir=${tempDir()}`);
    // Same Arabic-path argv issue as upload_tmp_dir: keep PHP's own error
    // log in the ASCII temp dir too (main.log still captures PHP stderr).
    args.push("-d", `error_log=${path.join(tempDir(), "php-errors.log")}`);
    // EGPCS (not the php.ini default GPCS): without "E", $_ENV stays empty
    // in the php -S server process, and Laravel's storagePath() — which
    // reads $_ENV/$_SERVER directly, unlike env() — falls back to a
    // storage/ folder inside the (read-only) install dir that does not
    // exist, so the device-token write throws a 500 "Server Error" on
    // every protected request while /api/health still answers 200.
    args.push("-d", "variables_order=EGPCS");
    args.push("-d", "log_errors=On");
    args.push("-d", "display_errors=Off");
  }
  return args;
}

function runArtisan(phpBin, backendDir, artisanArgs, timeoutMs = 120000) {
  const label = `php artisan ${artisanArgs.join(" ")}`;
  try {
    const out = execFileSync(phpBin, [...phpArgs(phpBin), "artisan", ...artisanArgs], {
      cwd: backendDir,
      env: backendEnv(backendDir),
      windowsHide: true,
      timeout: timeoutMs,
      encoding: "utf8",
    });
    log(label, "OK", out ? `\n${out.trim()}` : "");
    return true;
  } catch (err) {
    log(label, "FAILED", err);
    if (err.stdout) log("stdout:", String(err.stdout));
    if (err.stderr) log("stderr:", String(err.stderr));
    return false;
  }
}

// ---------- health / port ----------
function checkHealth(port = apiPort) {
  return new Promise((resolve) => {
    const req = http.get(`http://${API_HOST}:${port}/api/health`, (res) => {
      res.resume();
      resolve(res.statusCode === 200);
    });
    req.on("error", () => resolve(false));
    req.setTimeout(1500, () => {
      req.destroy();
      resolve(false);
    });
  });
}

async function waitForHealth(timeoutMs = 60000) {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    if (backendProcess && backendProcess.exitCode !== null) return false;
    if (await checkHealth()) return true;
    await new Promise((r) => setTimeout(r, 400));
  }
  return false;
}

function isPortFree(port) {
  return new Promise((resolve) => {
    const server = net.createServer();
    server.once("error", () => resolve(false));
    server.listen(port, API_HOST, () => server.close(() => resolve(true)));
  });
}

async function choosePort() {
  if (await isPortFree(PREFERRED_API_PORT)) return PREFERRED_API_PORT;
  // 8000 taken (another app, or an orphan backend): use any free port.
  // The frontend gets the real base URL over IPC, so this is transparent.
  const free = await new Promise((resolve) => {
    const server = net.createServer();
    server.listen(0, API_HOST, () => {
      const port = server.address().port;
      server.close(() => resolve(port));
    });
    server.once("error", () => resolve(PREFERRED_API_PORT));
  });
  log(`Port ${PREFERRED_API_PORT} busy, using ${free} instead`);
  return free;
}

async function ensureBackendRunning() {
  const backendDir = resolveBackendDir();
  const phpBin = resolvePhpBinary();
  log("Packaged:", app.isPackaged, "| backend:", backendDir, "| php:", phpBin);
  if (app.isPackaged) log("Data dir (userData):", dataDir(), "| PHP temp dir:", tempDir());

  if (!fs.existsSync(path.join(backendDir, "artisan"))) {
    log("ERROR: Backend artisan not found at:", backendDir);
    return false;
  }

  // Dev only: reuse an already-running backend (start_app.bat flow).
  if (!app.isPackaged && (await checkHealth(PREFERRED_API_PORT))) {
    apiPort = PREFERRED_API_PORT;
    log("Reusing already-running dev backend on", apiPort);
    return true;
  }

  ensureWritableLayout(backendDir);
  apiPort = await choosePort();

  // Sanity: can PHP itself start on this machine? (missing VC++ runtime etc.)
  try {
    const version = execFileSync(phpBin, [...phpArgs(phpBin), "-v"], {
      windowsHide: true,
      timeout: 30000,
      encoding: "utf8",
    });
    log("PHP version:", version.split("\n")[0]);
    const modules = execFileSync(phpBin, [...phpArgs(phpBin), "-m"], {
      windowsHide: true,
      timeout: 30000,
      encoding: "utf8",
    });
    const needed = ["pdo_sqlite", "sqlite3", "mbstring", "openssl", "curl", "fileinfo", "zip"];
    const missing = needed.filter(
      (m) => !new RegExp(`^${m}$`, "im").test(modules)
    );
    if (missing.length) log("WARNING: missing PHP extensions:", missing.join(", "));
  } catch (err) {
    log("ERROR: PHP binary failed to start:", err);
    if (err.stderr) log("stderr:", String(err.stderr));
    return false;
  }

  runArtisan(phpBin, backendDir, ["migrate", "--force"]);
  runArtisan(phpBin, backendDir, ["app:device-token"]);

  // Spawn php -S directly (not `artisan serve`): artisan serve strips most
  // env vars before handing over to its child server process, which would
  // drop DB_DATABASE / LARAVEL_STORAGE_PATH / APP_KEY set above.
  const router = fs.existsSync(path.join(backendDir, "server.php"))
    ? path.join(backendDir, "server.php")
    : path.join(
        backendDir,
        "vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
      );
  backendProcess = spawn(
    phpBin,
    [...phpArgs(phpBin), "-S", `${API_HOST}:${apiPort}`, router],
    {
      cwd: path.join(backendDir, "public"),
      env: backendEnv(backendDir),
      windowsHide: true,
    }
  );
  startedBackendByUs = true;
  backendProcess.stdout.on("data", (d) => log("[php]", String(d).trimEnd()));
  backendProcess.stderr.on("data", (d) => log("[php:err]", String(d).trimEnd()));
  backendProcess.on("error", (err) => log("ERROR: backend spawn failed:", err));
  backendProcess.on("exit", (code, signal) => {
    log("Backend process exited, code:", code, "signal:", signal);
    backendProcess = null;
  });

  const healthy = await waitForHealth(60000);
  log(healthy ? `Backend healthy at ${apiBaseUrl()}` : "ERROR: backend did not become healthy");
  return healthy;
}

function readOrGenerateDeviceToken() {
  const backendDir = resolveBackendDir();
  const tokenPath = path.join(storageDir(backendDir), "app", "device_token");
  if (!fs.existsSync(tokenPath)) {
    ensureWritableLayout(backendDir);
    runArtisan(resolvePhpBinary(), backendDir, ["app:device-token"], 60000);
  }
  if (fs.existsSync(tokenPath)) {
    return fs.readFileSync(tokenPath, "utf8").trim();
  }
  log("ERROR: device token not found at", tokenPath);
  return "";
}

function createWindow() {
  mainWindow = new BrowserWindow({
    width: 1400,
    height: 900,
    minWidth: 1000,
    minHeight: 650,
    show: true,
    title: "نظام الحضور الجامعي",
    icon: path.join(__dirname, "icon.png"),
    backgroundColor: "#faf6ee",
    webPreferences: {
      preload: path.join(__dirname, "preload.cjs"),
      contextIsolation: true,
      nodeIntegration: false,
    },
  });

  mainWindow.once("ready-to-show", () => {
    mainWindow.show();
    mainWindow.focus();
  });

  mainWindow.webContents.on("did-finish-load", () => {
    log("[electron] renderer loaded:", mainWindow.webContents.getURL());
  });

  mainWindow.webContents.on("did-fail-load", (_e, code, desc, url) => {
    log("[electron] renderer failed:", code, desc, url);
  });

  mainWindow.webContents.on("console-message", (_e, level, message) => {
    if (level >= 2) log("[renderer console]", message);
  });

  mainWindow.webContents.session.on("will-download", (_event, item) => {
    const defaultName = item.getFilename() || "download";
    const defaultPath = path.join(app.getPath("downloads"), defaultName);
    item.setSaveDialogOptions({
      title: "حفظ الملف",
      defaultPath,
    });
  });

  const devUrl = process.env.ELECTRON_START_URL;
  const distIndex = path.join(__dirname, "../dist/index.html");
  if (!app.isPackaged && devUrl) {
    mainWindow.loadURL(devUrl);
  } else if (fs.existsSync(distIndex)) {
    mainWindow.loadFile(distIndex);
  } else {
    mainWindow.loadURL("http://127.0.0.1:5173");
  }
}

// One running copy only: a second launch just focuses the first window,
// instead of fighting over the backend port/database.
const gotLock = app.requestSingleInstanceLock();
if (!gotLock) {
  app.quit();
} else {
  app.on("second-instance", () => {
    if (mainWindow) {
      if (mainWindow.isMinimized()) mainWindow.restore();
      mainWindow.focus();
    }
  });

  app.whenReady().then(async () => {
    log("=== Smart Attendance starting ===");
    const healthy = await ensureBackendRunning();

    ipcMain.handle("get-device-token", () => readOrGenerateDeviceToken());
    ipcMain.handle("get-api-base-url", () => apiBaseUrl());

    createWindow();

    if (!healthy) {
      dialog.showMessageBox(mainWindow, {
        type: "error",
        title: "نظام الحضور الجامعي",
        message: "البرنامج مش قادر يشغّل السيرفر المحلي.",
        detail:
          "جرّب تقفل البرنامج وتفتحه تاني. لو المشكلة فضلت موجودة، ابعت ملف السجل ده للدعم:\n" +
          (logFilePath() || ""),
      });
    }
  });
}

app.on("will-quit", () => {
  if (startedBackendByUs && backendProcess && !backendProcess.killed) {
    try {
      backendProcess.kill();
    } catch {
      // ignore
    }
  }
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin") {
    app.quit();
  }
});

app.on("activate", () => {
  if (BrowserWindow.getAllWindows().length === 0) {
    createWindow();
  }
});
