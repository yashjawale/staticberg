/** Rebuilds the installable plugin when packaged source files change. */

import { spawn } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const projectRoot = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  "..",
);
const watchedRootFiles = new Set([
  "staticberg.php",
  "uninstall.php",
  "README.md",
  "composer.json",
  "composer.lock",
]);
const watchers = new Map();
let buildProcess;
let buildPending = false;
let debounceTimer;
let stopping = false;

function scheduleBuild() {
  if (stopping) {
    return;
  }
  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(
    () => {
      if (buildProcess) {
        buildPending = true;
        return;
      }
      runBuild();
    },
    "1" === process.env.STATICBERG_DEV ? 1000 : 250,
  );
}

function runBuild() {
  console.log("\nSource changed; rebuilding the installable plugin…");
  buildProcess = spawn("npm", ["run", "build"], {
    cwd: projectRoot,
    stdio: "inherit",
  });
  buildProcess.on("exit", (code, signal) => {
    buildProcess = undefined;
    if (signal) {
      console.error(`Plugin build stopped by ${signal}.`);
    } else if (0 !== code) {
      console.error(`Plugin build failed with exit code ${code}.`);
    } else {
      console.log("Plugin build is ready at build/staticberg.");
    }
    if (buildPending && !stopping) {
      buildPending = false;
      scheduleBuild();
    }
  });
}

function watchDirectory(directory) {
  if (watchers.has(directory)) {
    return;
  }
  try {
    const watcher = fs.watch(directory, (eventType, filename) => {
      if (!filename) {
        return;
      }
      const changedPath = path.join(directory, filename.toString());
      try {
        if (fs.statSync(changedPath).isDirectory()) {
          watchTree(changedPath);
        }
      } catch {
        // A removed file is still a package change; its former directory remains watched.
      }
      if ("rename" === eventType || fs.existsSync(changedPath)) {
        scheduleBuild();
      }
    });
    watchers.set(directory, watcher);
  } catch (error) {
    console.warn(
      `Could not watch ${path.relative(projectRoot, directory)}: ${error.message}`,
    );
  }
}

function watchTree(directory) {
  watchDirectory(directory);
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    if (entry.isDirectory()) {
      watchTree(path.join(directory, entry.name));
    }
  }
}

function close() {
  stopping = true;
  clearTimeout(debounceTimer);
  for (const watcher of watchers.values()) {
    watcher.close();
  }
  if (buildProcess) {
    buildProcess.kill("SIGTERM");
  }
}

watchTree(path.join(projectRoot, "src"));
watchTree(path.join(projectRoot, "scripts"));
const languagesDirectory = path.join(projectRoot, "languages");
if (fs.existsSync(languagesDirectory)) {
  watchTree(languagesDirectory);
}
const rootWatcher = fs.watch(projectRoot, (_eventType, filename) => {
  if (filename && watchedRootFiles.has(filename.toString())) {
    scheduleBuild();
  }
});
watchers.set(projectRoot, rootWatcher);

console.log("Watching plugin sources. Press Ctrl+C to stop.");
if ("1" !== process.env.STATICBERG_SKIP_INITIAL_BUILD) {
  runBuild();
}
process.on("SIGINT", close);
process.on("SIGTERM", close);
