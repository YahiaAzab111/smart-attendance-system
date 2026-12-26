const { contextBridge, ipcRenderer } = require("electron");

contextBridge.exposeInMainWorld("electronAPI", {
  platform: process.platform,
  getDeviceToken: () => ipcRenderer.invoke("get-device-token"),
  getApiBaseUrl: () => ipcRenderer.invoke("get-api-base-url"),
});
