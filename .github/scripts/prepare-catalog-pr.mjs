// Runs in the read-only job. Only the candidate and a review summary cross
// into the publishing job. No Postman content is evaluated as shell input.
import { execFileSync } from "node:child_process";
import { appendFile, readFile, writeFile } from "node:fs/promises";
import { join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { compareCatalogs } from "../../bin/check-catalog.mjs";

export function prepareProposal(current, candidate, pending, runUrl) {
  const report = compareCatalogs(current, candidate);
  if (report.status !== "drift") throw new Error("Expected a changed catalog.");
  // A fresh generation timestamp or a reordered collection must not invalidate reviews.
  if (pending && compareCatalogs(pending, candidate).status === "current") return null;

  const routes = ids => ids.map(id => `\`${id}\``).join(", ") || "none";
  const kinds = new Map(candidate.endpoints.map(e => [e.id, e.kind]));
  const writes = report.added.filter(id => kinds.get(id) !== "read");
  return [
    "## Organilog catalog update",
    "",
    `The [published collection](${report.source}) now lists **${report.published_endpoints}** routes. The bundled catalog has **${report.bundled_endpoints}**.`,
    "",
    `- Added (${report.added.length}) — ${routes(report.added)}`,
    `- Removed (${report.removed.length}) — ${routes(report.removed)}`,
    `- Changed (${report.changed.length}) — ${routes(report.changed.map(e => e.id))}`,
    `- Catalog metadata fields changed — ${report.metadata.length}`,
    "",
    `**New write routes (${writes.length})** — ${routes(writes)}`,
    "",
    "Review permissions, documentation and examples before merging. Approve the CI run if GitHub requests it.",
    `See the [comparison report](${runUrl}) for field-level changes. No live Organilog requests were made.`,
    "",
  ].join("\n");
}

async function main() {
  const { RUNNER_TEMP, GITHUB_REPOSITORY, GITHUB_REPOSITORY_OWNER, GITHUB_SERVER_URL,
    GITHUB_RUN_ID, GITHUB_STEP_SUMMARY, GITHUB_OUTPUT, BASE, PROPOSAL } = process.env;
  const dir = join(RUNNER_TEMP, "catalog-sync");
  const api = path => JSON.parse(execFileSync("gh", ["api", `repos/${GITHUB_REPOSITORY}/${path}`],
    { encoding: "utf8", maxBuffer: 8 * 1024 * 1024 }));
  const query = new URLSearchParams({ state: "open", base: BASE, head: `${GITHUB_REPOSITORY_OWNER}:${PROPOSAL}` });
  const [pr] = api(`pulls?${query}`);
  const pending = pr && api(`contents/data/catalog.json?ref=${pr.head.sha}`);
  const body = prepareProposal(
    JSON.parse(await readFile("data/catalog.json", "utf8")),
    JSON.parse(await readFile(join(dir, "catalog.candidate.json"), "utf8")),
    pending && JSON.parse(Buffer.from(pending.content, "base64").toString("utf8")),
    `${GITHUB_SERVER_URL}/${GITHUB_REPOSITORY}/actions/runs/${GITHUB_RUN_ID}`,
  );
  if (body === null) {
    await appendFile(GITHUB_STEP_SUMMARY, `\n[PR #${pr.number}](${pr.html_url}) already proposes these changes.\n`);
    return;
  }
  await writeFile(join(dir, "pull-request.md"), body);
  await appendFile(GITHUB_OUTPUT, "propose=true\n");
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  await main();
}
