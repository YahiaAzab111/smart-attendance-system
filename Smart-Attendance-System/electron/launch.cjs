const { spawn } = require("child_process");
const path = require("path");
const electronPath = require("electron");

const projectRoot = path.resolve(__dirname, "..");
const env = { ...process.env };
delete env.ELECTRON_RUN_AS_NODE;

if (process.argv.includes("--dev") && !env.ELECTRON_START_URL) {
  env.ELECTRON_START_URL = "http://127.0.0.1:5173";
}

const child = spawn(electronPath, [projectRoot], {
  stdio: "inherit",
  env,
});

child.on("close", (code) => {
  process.exit(code ?? 0);
});
