import assert from "node:assert/strict";
import { execFileSync, spawnSync } from "node:child_process";
import { readFile, rm, writeFile } from "node:fs/promises";
import path from "node:path";
import { fileURLToPath } from "node:url";

const repository = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  "..",
);
const fixtureDirectory = path.join(repository, "tests", ".admin-source-http");
const wp = (...args) =>
  execFileSync("npx", ["wp-env", "run", "cli", "--", "wp", ...args], {
    cwd: repository,
    encoding: "utf8",
  });
const environment = execFileSync("npx", ["wp-env", "status"], {
  cwd: repository,
  encoding: "utf8",
});
const origin = environment.match(/url:\s+(https?:\/\/\S+)/)?.[1];
assert.ok(origin, "wp-env did not report a site URL.");
let auth;
let setupComplete = false;

const cookieHeader = () =>
  [
    `wordpress_${auth.hash}=${auth.auth}`,
    `wordpress_sec_${auth.hash}=${auth.secure}`,
    `wordpress_logged_in_${auth.hash}=${auth.logged}`,
  ].join("; ");
const request = async (action, nonce) => {
  const form = new FormData();
  form.set("action", action);
  form.set("_wpnonce", nonce);
  return fetch(`${origin}/wp-admin/admin-post.php`, {
    method: "POST",
    headers: { Cookie: cookieHeader() },
    body: form,
    redirect: "manual",
  });
};

try {
  wp(
    "eval-file",
    "/var/www/html/wp-content/plugins/staticberg/tests/admin-source-http-setup.php",
  );
  setupComplete = true;
  auth = JSON.parse(
    await readFile(path.join(fixtureDirectory, "auth.json"), "utf8"),
  );
  const backup = JSON.parse(
    await readFile(path.join(fixtureDirectory, "backup.json"), "utf8"),
  );

  const staleCleanup = await request(
    "staticberg_test_source_cleanup",
    auth.cleanup,
  );
  assert.equal(
    staleCleanup.status,
    200,
    "Could not clear isolated admin test storage.",
  );

  const archive = await readFile(path.join(fixtureDirectory, "source.zip"));
  const uploadForm = new FormData();
  uploadForm.set("action", "staticberg_import_source");
  uploadForm.set("_wpnonce", auth.nonce);
  uploadForm.set("setup_dependencies", "1");
  uploadForm.set(
    "source_zip",
    new Blob([archive], { type: "application/zip" }),
    "portable-source.zip",
  );
  const imported = await fetch(`${origin}/wp-admin/admin-post.php`, {
    method: "POST",
    headers: { Cookie: cookieHeader() },
    body: uploadForm,
    redirect: "manual",
  });
  assert.equal(
    imported.status,
    302,
    "Admin import did not redirect after the ZIP upload.",
  );
  assert.match(
    imported.headers.get("location") ?? "",
    /staticberg_source_status=imported/,
    "Admin import did not report success.",
  );
  assert.equal(
    wp("option", "get", "staticberg_source_identity").trim(),
    backup.source_id,
    "Admin import did not link the fixture source identity.",
  );

  const duplicate = await request("staticberg_import_source", auth.nonce);
  assert.equal(
    duplicate.status,
    302,
    "A second import did not return the expected redirect.",
  );
  assert.match(
    duplicate.headers.get("location") ?? "",
    /source_already_linked/,
    "A second import was not rejected for the linked workspace.",
  );

  const download = await request("staticberg_export_source", auth.nonce);
  assert.equal(
    download.status,
    200,
    `Admin source download did not stream a ZIP response: ${download.headers.get("location") ?? "no redirect target"}`,
  );
  assert.match(
    download.headers.get("content-type") ?? "",
    /application\/zip/,
    "Admin source download returned the wrong content type.",
  );
  const zipPath = path.join(fixtureDirectory, "download.zip");
  await writeFile(zipPath, new Uint8Array(await download.arrayBuffer()));
  const zipCheck = spawnSync("unzip", ["-t", zipPath], { encoding: "utf8" });
  assert.equal(
    zipCheck.status,
    0,
    `Admin source download was not a valid ZIP: ${zipCheck.stderr}`,
  );
} finally {
  if (setupComplete && auth) {
    try {
      const storageCleanup = await request(
        "staticberg_test_source_cleanup",
        auth.cleanup,
      );
      assert.equal(
        storageCleanup.status,
        200,
        "Admin test private storage was not cleaned.",
      );
    } finally {
      wp(
        "eval-file",
        "/var/www/html/wp-content/plugins/staticberg/tests/admin-source-http-cleanup.php",
      );
      await rm(fixtureDirectory, { recursive: true, force: true });
    }
  }
}
