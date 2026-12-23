import assert from "node:assert/strict";
import fs from "node:fs";
import { execFileSync } from "node:child_process";
import path from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const workflow = fs.readFileSync(path.join(root, ".github/workflows/phpreleaser.yml"), "utf8");
const validateJob = workflow.slice(workflow.indexOf("  validate:"), workflow.indexOf("  package:"));
const packageJob = workflow.slice(workflow.indexOf("  package:"), workflow.indexOf("  publish:"));
const publishJob = workflow.slice(workflow.indexOf("  publish:"));
const prWorkflowPath = path.join(root, ".github/workflows/validate-release-controls.yml");
const prWorkflow = fs.existsSync(prWorkflowPath) ? fs.readFileSync(prWorkflowPath, "utf8") : "";

test("Woo publication is only repository-dispatched from default-branch controls", () => {
  assert.match(workflow, /repository_dispatch:\s*\n\s+types:\s*\[plugin-release-approved\]/);
  assert.match(workflow, /github\.event\.client_payload\.source_sha/);
  assert.match(workflow, /github\.event\.client_payload\.version/);
  assert.match(workflow, /keys \| sort == \[\"source_sha\", \"version\"\]/);
  assert.doesNotMatch(workflow, /workflow_dispatch:|pull_request:/);
  assert.doesNotMatch(workflow, /push:\s*\n\s*tags:/);
  assert.match(workflow, /^permissions:\s*\n\s+contents: read$/m);
  assert.doesNotMatch(workflow, /issues: write|pull-requests: write|packages: write/);
  assert.doesNotMatch(workflow, /payment-gateway-release-orchestrator|workflow_call/);
  assert.match(workflow, /refs\/heads\/main/);
  assert.match(workflow, /github\.event\.repository\.default_branch/);
  assert.match(workflow, /github\.ref_protected/);
  assert.match(workflow, /WORKFLOW_REF_PROTECTED" != "true"/);
  assert.match(workflow, /\.github\/release-policy\.json/);
});

test("Woo PR validation is separate and cannot publish", () => {
  assert.ok(prWorkflow, "read-only PR validation workflow must exist");
  assert.match(prWorkflow, /pull_request:/);
  assert.match(prWorkflow, /^permissions:\s*\n\s+contents: read$/m);
  assert.doesNotMatch(prWorkflow, /contents: write|repository_dispatch:|workflow_dispatch:|GH_TOKEN:/);
  assert.match(prWorkflow, /node --test tests\/\*\.test\.mjs/);
});

test("Woo PR validation fetches the pinned parent source", () => {
  assert.match(prWorkflow, /ref: \$\{\{ github\.event\.pull_request\.head\.sha \}\}/);
  assert.match(prWorkflow, /fetch-depth: 0/);
});

test("Woo publication fetches release-control history before validating its pinned source", () => {
  const controlsCheckout = workflow.match(
    /- name: Checkout release controls\n([\s\S]*?)(?=\n\s+- name:)/,
  );
  assert.ok(controlsCheckout, "release-controls checkout must exist");
  assert.match(controlsCheckout[1], /fetch-depth: 0/);
});

test("Woo PR validation proves the checked-out source against authoritative HPOS", () => {
  const checkout = prWorkflow.indexOf("Checkout pull request source");
  const setupNode = prWorkflow.indexOf("Set up Node.js");
  const nodeTests = prWorkflow.indexOf("node --test");
  const install = prWorkflow.indexOf("npm ci");
  const start = prWorkflow.indexOf("npm run wp-env -- start");
  const enable = prWorkflow.indexOf("woocommerce_custom_orders_table_enabled yes");
  const disableSync = prWorkflow.indexOf("woocommerce_custom_orders_table_data_sync_enabled no");
  const integration = prWorkflow.indexOf("wp eval-file wp-content/plugins/payment-gateway-plugin-woocommerce/tests/hpos-integration.php");
  const stop = prWorkflow.indexOf("npm run wp-env -- stop");

  assert.ok(checkout >= 0 && setupNode > checkout && nodeTests > setupNode && install > nodeTests && start > install);
  assert.ok(enable > start && disableSync > enable && integration > disableSync && stop > integration);
  assert.match(prWorkflow, /ref: \$\{\{ github\.event\.pull_request\.head\.sha \}\}/);
  assert.match(prWorkflow, /actions\/setup-node@8fccf151e3ba8038c300f83b40c8fd1e94f9c5ce\s+#\s+v7\.2\.0/);
  assert.match(prWorkflow, /sh scripts\/check-php\.sh \/plugin woocommerce/);
  assert.match(prWorkflow, /if: always\(\)[\s\S]*?npm run wp-env -- stop/);
  assert.equal((prWorkflow.match(/uses: actions\/checkout@/g) ?? []).length, 2, "HPOS and the PHP matrix must each check out the PR source");
});

test("HPOS commands have a bounded PHP budget before WordPress bootstrap", () => {
  for (const source of [validateJob, prWorkflow]) {
    const commands = source.split("\n").filter((line) => /npm run wp-env -- run cli /.test(line));
    assert.equal(commands.length, 3);
    for (const command of commands) {
      assert.match(command, /run cli php -d memory_limit=512M \/usr\/local\/bin\/wp /);
    }
  }
});

test("every action in Woo release-control workflows is pinned to a reviewed commit", () => {
  const actionLines = `${workflow}\n${prWorkflow}`.split("\n").filter((line) => /\buses:/.test(line));
  assert.ok(actionLines.length > 0);
  for (const line of actionLines) {
    assert.match(line, /uses:\s+[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+@[0-9a-f]{40}\s+#\s+v\S+\s*$/);
  }
});

test("exact-source validation and genuine HPOS succeed before write-scoped publication", () => {
  assert.match(workflow, /validate:\s*\n[\s\S]*?permissions:\s*\n\s+contents: read/);
  assert.match(workflow, /php tests\/ipn-v2-receiver\.test\.php/);
  assert.match(workflow, /npm ci/);
  assert.match(workflow, /npm run wp-env -- start/);
  assert.match(workflow, /woocommerce_custom_orders_table_enabled yes/);
  assert.match(workflow, /woocommerce_custom_orders_table_data_sync_enabled no/);
  assert.match(workflow, /wp eval-file wp-content\/plugins\/payment-gateway-plugin-woocommerce\/tests\/hpos-integration\.php/);
  assert.match(workflow, /publish:\s*\n[\s\S]*?needs: \[validate, package\][\s\S]*?permissions:\s*\n\s+contents: write/);
  assert.match(workflow, /needs\.validate\.result/);
  assert.match(workflow, /actions\/upload-artifact@[0-9a-f]{40}/);
  assert.match(workflow, /actions\/download-artifact@[0-9a-f]{40}/);
  assert.match(workflow, /php "\$GITHUB_WORKSPACE\/release-control\/\$PREPARE_SCRIPT" "\$PLUGIN_RELEASE_VERSION"/);
  assert.doesNotMatch(workflow, /\(cd "\$PACKAGE_DIR" && php "\$PREPARE_SCRIPT"/);

  const publish = workflow.slice(workflow.indexOf("  publish:"));
  assert.doesNotMatch(publish, /payment-gateway-plugin-woocommerce|prepare-release\.php|git archive/);
  for (const checkout of workflow.matchAll(/uses: actions\/checkout@[\s\S]*?(?=\n\s*- name:|\n\s*$)/g)) {
    assert.match(checkout[0], /persist-credentials: false/);
  }
  const tokenLines = workflow.split("\n").filter((line) => /GH_TOKEN:/.test(line));
  assert.ok(tokenLines.length > 0);
  assert.ok(tokenLines.every((line) => /^ {10}GH_TOKEN:/.test(line)), "GH_TOKEN must be scoped to an exact step");
});

test("publication resumes a verified draft and publishes only after exact asset readback", () => {
  const policy = workflow.indexOf("Validate trusted release manifest, policy, and source");
  const bundle = workflow.indexOf("Transfer validated release bundle");
  const publish = workflow.indexOf("  publish:");
  assert.ok(policy >= 0 && bundle > policy && publish > bundle);
  assert.match(workflow, /scripts\/validate-release-policy\.mjs/);
  assert.match(workflow, /sha256sum/);
  assert.match(workflow, /artifactSha256/);
  assert.match(workflow, /checksumAssetName/);
  assert.match(workflow, /validationJobResult/);
  assert.match(workflow, /publish-release\.mjs/);
  assert.match(workflow, /draft/i);
  assert.match(workflow, /release-bundle/);
  assert.doesNotMatch(workflow, /allowUpdates|--clobber|release-action|zip-release/);
});

test("release archive selects only production files from the exact source", () => {
  const command = workflow.match(/^ +git -C payment-gateway-plugin-woocommerce archive "\$SOURCE_SHA" -- (.+) \| tar -x -C "\$PACKAGE_DIR"$/m);
  assert.ok(command, "packaging must select explicit paths from the exact source");
  const paths = command[1].trim().split(/\s+/);
  const archive = execFileSync("git", ["-C", root, "archive", "HEAD", "--", ...paths]);
  const entries = execFileSync("tar", ["-tf", "-"], { input: archive, encoding: "utf8" })
    .trim().split(/\r?\n/).filter((entry) => !entry.endsWith("/"));
  assert.deepEqual(entries.sort(), ["woocommerce-payment-gateway-app.php", "includes/class-payment-gateway-app-api-error-context.php", "README.md"].sort(),
    "archive must contain exactly the production files, with no development or unrelated files");
  const prepare = workflow.indexOf('(cd "$PACKAGE_DIR" && php');
  assert.ok(prepare > command.index, "select production files before preparing release versions");
});

test("generated release notes leave the plugin package before archiving", () => {
  const prepare = workflow.indexOf('(cd "$PACKAGE_DIR" && php');
  const notes = workflow.indexOf('mv "$PACKAGE_DIR/$RELEASE_NOTES_FILE" release-bundle/release-notes.md');
  const zip = workflow.indexOf('zip -qr');
  assert.ok(prepare >= 0 && notes > prepare && zip > notes,
    "retain generated notes for publication without shipping them inside the ZIP");
});

test("trusted source admission precedes selected-source and control regressions", () => {
  const identity = validateJob.indexOf("Verify selected source identity");
  const policy = validateJob.indexOf("node release-control/scripts/validate-release-policy.mjs");
  const selectedTests = validateJob.indexOf("Validate selected plugin PHP regressions");
  const controlTests = validateJob.indexOf("Validate release-control regressions");
  assert.ok(identity >= 0 && policy > identity && selectedTests > policy && controlTests > policy);
  const npm = validateJob.indexOf("npm ci");
  assert.ok(npm === -1 || npm > policy, "source tooling must run only after admission");
  assert.match(validateJob, /- name: Validate trusted release manifest, policy, and source\n        id: admit_source\n/);
  assert.match(validateJob, /- name: Stop WordPress\n        if: \$\{\{ always\(\) && steps\.admit_source\.outcome == 'success' \}\}/,
    "rejected source must not execute even the always-run npm cleanup");
  assert.doesNotMatch(validateJob, /zip -qr|sha256sum|actions\/upload-artifact|outputs:/,
    "the runner executing source tests must not produce the release bundle or job outputs");
});

test("a fresh read-only package job independently admits source and builds without running it", () => {
  assert.ok(workflow.includes("\n  package:\n"), "packaging requires a separate job");
  assert.match(packageJob, /needs: validate\n/);
  assert.match(packageJob, /runs-on: ubicloud-standard-2-ubuntu-2604\n/);
  assert.match(packageJob, /timeout-minutes: 15\n/);
  assert.match(packageJob, /permissions:\n      contents: read\n/);
  for (const [name, ref] of [
    ["Checkout release controls", "${{ github.sha }}"],
    ["Checkout selected plugin source", "${{ env.SOURCE_SHA }}"],
  ]) {
    const checkout = packageJob.match(new RegExp(`- name: ${name}\\n([\\s\\S]*?)(?=\\n      - name:)`));
    assert.ok(checkout, `${name} must use a fresh checkout`);
    assert.ok(checkout[1].includes(`ref: ${ref}\n`));
    assert.match(checkout[1], /fetch-depth: 0\n/);
    assert.match(checkout[1], /persist-credentials: false\n/);
  }
  assert.match(packageJob, /CHECKED_OUT_SHA="\$\(git rev-parse HEAD\)"/);
  assert.match(packageJob, /"\$CHECKED_OUT_SHA" != "\$SOURCE_SHA"/);
  const identity = packageJob.indexOf("Verify selected source identity");
  const policy = packageJob.indexOf("node release-control/scripts/validate-release-policy.mjs");
  const build = packageJob.indexOf("Build exact versioned archive, checksum, and validation evidence");
  const upload = packageJob.indexOf("Transfer validated release bundle");
  assert.ok(identity >= 0 && policy > identity && build > policy && upload > build);
  assert.match(packageJob, /--output plugin-release-validation\.json/);
  assert.match(packageJob, /php "\$GITHUB_WORKSPACE\/release-control\/\$PREPARE_SCRIPT"/);
  assert.doesNotMatch(packageJob, /npm|node --test|php (?:tests|release-control\/tests)\/|actions\/(?:cache|download-artifact)|needs\.validate\.outputs|contents: write/,
    "packaging must not execute source tooling or consume outputs from the test runner");
});

test("publication requires both jobs and the exact immutable package artifact", () => {
  assert.match(packageJob, /outputs:\n      artifact_id: \$\{\{ steps\.release_bundle\.outputs\.artifact-id \}\}/);
  assert.match(packageJob, /- name: Transfer validated release bundle\n        id: release_bundle\n        uses: actions\/upload-artifact@/);
  assert.equal((workflow.match(/uses: actions\/upload-artifact@/g) ?? []).length, 1);
  assert.match(publishJob, /needs: \[validate, package\]\n/);
  assert.match(publishJob, /if: \$\{\{ needs\.validate\.result == 'success' && needs\.package\.result == 'success' \}\}/);
  const download = publishJob.match(/- name: Download validated release bundle\n([\s\S]*?)(?=\n      - name:)/);
  assert.ok(download);
  assert.match(download[1], /artifact-ids: \$\{\{ needs\.package\.outputs\.artifact_id \|\| 'missing' \}\}/);
  assert.match(download[1], /merge-multiple: true\n/);
  assert.match(download[1], /path: release-bundle/);
  assert.doesNotMatch(download[1], /^\s+(?:name|pattern|run-id):/m,
    "a missing output must not fall back to downloading artifacts by name or all artifacts");
  assert.match(publishJob, /VALIDATION_JOB_RESULT: \$\{\{ needs\.validate\.result \}\}/);
  assert.doesNotMatch(validateJob + packageJob, /contents: write|GH_TOKEN:/);
});

test("regression guard: the validation workflow routes fork pull requests to the GitHub-hosted runner", () => {
  const validation = fs.readFileSync(path.join(root, ".github/workflows/validate-release-controls.yml"), "utf8");
  assert.match(validation, /^  pull_request:/m);
  assert.doesNotMatch(validation, /pull_request_target/);
  const runners = [...validation.matchAll(/^\s+runs-on: (.+)$/gm)].map((match) => match[1]);
  assert.deepEqual(runners, [
    "${{ github.event.pull_request.head.repo.full_name == github.repository && 'ubicloud-standard-2-ubuntu-2604' || 'ubuntu-24.04' }}",
    "${{ github.event.pull_request.head.repo.full_name == github.repository && 'ubicloud-standard-2-ubuntu-2604' || 'ubuntu-24.04' }}",
  ], "fork pull requests must fall back to the GitHub-hosted runner");
  assert.match(validation, /permissions:\n\s+contents: read\n/);
});

// PG-764: runner images ship their own Node, and a floating setup-node version
// resolves to whatever release the runner has cached. CVE-2026-143945 is fixed
// in 26.15.1, so every job that runs Node tooling sets up exactly that release
// before its first Node step.
const PINNED_NODE = "26.15.1";
const NODE_TOOL = /(?:^|[\s;&|(`'"=])(?:node|npm|pnpm|npx|corepack)(?=\s|$|;)/m;
const SCRIPT_REF =
  /(?:^|[\s;&|(])(?:bash\s+|sh\s+)?((?:\.\/)?(?:scripts|bin|tools)\/[\w./-]+\.(?:sh|mjs|js|cjs))/g;

function parseJobs(source) {
  const lines = source.split(/\r?\n/);
  const jobsAt = lines.findIndex((line) => /^jobs:\s*$/.test(line));
  const jobs = [];
  if (jobsAt === -1) return jobs;
  let job = null;
  let inSteps = false;
  let step = null;
  for (const line of lines.slice(jobsAt + 1)) {
    if (/^\S/.test(line)) break;
    const name = line.match(/^ {2}([\w-]+):\s*$/);
    if (name) {
      job = { name: name[1], steps: [] };
      jobs.push(job);
      inSteps = false;
      step = null;
    } else if (/^ {4}steps:\s*$/.test(line)) {
      inSteps = true;
    } else if (inSteps && /^ {6}- /.test(line)) {
      step = line.slice(8) + "\n";
      job.steps.push(step);
    } else if (inSteps && /^ {0,5}\S/.test(line)) {
      inSteps = false;
      step = null;
    } else if (step !== null) {
      job.steps[job.steps.length - 1] += line + "\n";
    }
  }
  return jobs;
}

function scriptRunsNode(baseDir, relative) {
  const file = path.join(baseDir, relative);
  if (!fs.existsSync(file)) return false;
  if (/\.(?:mjs|js|cjs)$/.test(relative)) return true;
  return fs
    .readFileSync(file, "utf8")
    .split("\n")
    .some((line) => !/^\s*#/.test(line) && NODE_TOOL.test(line));
}

function stepRunsNode(baseDir, step) {
  const run = step.search(/^\s*run:/m);
  if (run === -1) return false;
  const code = step
    .slice(run)
    .split("\n")
    .filter((line) => !/^\s*#/.test(line))
    .join("\n");
  if (NODE_TOOL.test(code)) return true;
  return [...code.matchAll(SCRIPT_REF)].some((m) => scriptRunsNode(baseDir, m[1].replace(/^\.\//, "")));
}

function unpinnedNodeJobs(source, baseDir = root) {
  return parseJobs(source)
    .filter((job) => {
      const firstNode = job.steps.findIndex((step) => stepRunsNode(baseDir, step));
      const firstSetup = job.steps.findIndex((step) => /uses:\s*actions\/setup-node@/.test(step));
      return firstNode !== -1 && (firstSetup === -1 || firstSetup > firstNode);
    })
    .map((job) => job.name);
}

function nodeVersions(source) {
  return [...source.matchAll(/^\s*node-version(?:-file)?:\s*(.+?)\s*$/gm)].map((m) =>
    m[1].replace(/^(['"])(.*)\1$/, "$2"),
  );
}

// Both release-control workflows are already bound into the release-control digest.
const allWorkflows = [
  ["phpreleaser.yml", workflow],
  ["validate-release-controls.yml", prWorkflow],
];

test("PG-764: every job that runs Node sets up the pinned release before its first Node step", () => {
  assert.ok(allWorkflows.some(([, source]) => /actions\/setup-node@/.test(source)));
  for (const [name, source] of allWorkflows) {
    assert.deepEqual(unpinnedNodeJobs(source), [], `${name} runs Node without a prior setup-node step`);
  }
});

test(`PG-764: every setup-node version is exactly ${PINNED_NODE}`, () => {
  for (const [name, source] of allWorkflows) {
    for (const version of nodeVersions(source)) {
      assert.equal(version, PINNED_NODE, `${name} selects Node ${version}`);
    }
  }
});

test("PG-764: the guard rejects Node steps that run before or without setup-node", () => {
  const setup = [
    "      - uses: actions/setup-node@8fccf151e3ba8038c300f83b40c8fd1e94f9c5ce",
    "        with:",
    `          node-version: ${PINNED_NODE}`,
  ];
  const workflow = [
    "jobs:",
    "  late:",
    "    steps:",
    "      - run: npm ci",
    ...setup,
    "  missing:",
    "    steps:",
    "      - name: Run",
    "        run: |",
    "          echo start",
    "          node --test",
    "  pinned:",
    "    steps:",
    ...setup,
    "      - run: pnpm test",
    "  no-node:",
    "    steps:",
    "      - run: echo node-version is not a command",
    "",
  ].join("\n");
  assert.deepEqual(unpinnedNodeJobs(workflow), ["late", "missing"]);
  assert.deepEqual(nodeVersions("          node-version: '26'\n          node-version-file: package.json\n"), [
    "26",
    "package.json",
  ]);
});
