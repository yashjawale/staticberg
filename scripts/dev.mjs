/** Starts the admin asset watcher and installable plugin watcher together. */

import { spawn, spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

const projectRoot = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  "..",
);
const npm = process.platform === "win32" ? "npm.cmd" : "npm";
const initialPluginBuild = spawnSync(npm, ["run", "build"], {
  cwd: projectRoot,
  stdio: "inherit",
});

if (0 !== initialPluginBuild.status) {
  console.warn(
    "Initial package build failed. Development watchers will still start; install the required PHP DOM and ZIP extensions to produce build/staticberg.",
  );
}

const children = [
  spawn(npm, ["run", "start:admin"], { cwd: projectRoot, stdio: "inherit" }),
  spawn(process.execPath, [path.join(projectRoot, "scripts/watch.mjs")], {
    cwd: projectRoot,
    stdio: "inherit",
    env: {
      ...process.env,
      STATICBERG_DEV: "1",
      STATICBERG_SKIP_ADMIN_BUILD: "1",
      STATICBERG_SKIP_INITIAL_BUILD: "1",
    },
  }),
];

let stopping = false;
function stop() {
  if (stopping) {
    return;
  }
  stopping = true;
  for (const child of children) {
    if (child.exitCode === null) {
      child.kill("SIGTERM");
    }
  }
}

for (const child of children) {
  child.on("error", (error) => {
    console.error(`A development watcher could not start: ${error.message}`);
    stop();
    process.exitCode = 1;
  });
  child.on("exit", (code, signal) => {
    if (!stopping) {
      console.error(
        `A development watcher exited${signal ? ` from ${signal}` : ` with code ${code}`}.`,
      );
      process.exitCode = 1;
      stop();
    }
  });
}

process.on("SIGINT", stop);
process.on("SIGTERM", stop);
console.log(
  "Admin assets and installable plugin are watching for changes. Press Ctrl+C to stop.",
);
