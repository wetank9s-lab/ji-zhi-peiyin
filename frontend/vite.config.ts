import { defineConfig } from "vite";
import uni from "@dcloudio/vite-plugin-uni";
import { execSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

// 版本与构建标识：真机上必须能一眼确认「跑的是哪一版」
const pkg = JSON.parse(readFileSync(resolve(__dirname, "package.json"), "utf8"));
const now = new Date();
const pad = (n: number) => String(n).padStart(2, "0");
const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}`;
let commit = "";
try {
    commit = execSync("git rev-parse --short HEAD", { stdio: ["ignore", "pipe", "ignore"] }).toString().trim();
} catch (e) {
    commit = "";
}
// 允许用 BUILD_ID 固定本次发布标识，保证小程序与 H5 两端一致
const buildId = (process.env.BUILD_ID || "").trim() || (commit ? `${stamp}-${commit}` : stamp);

export default defineConfig({
    plugins: [uni()],
    define: {
        __APP_VERSION__: JSON.stringify(pkg.version || "0.0.0"),
        __APP_BUILD__: JSON.stringify(buildId),
    },
});
