// A throwaway MySQL server for the suites that drive a real driver against a
// real server: the capability broker's differential corpus, the Functions
// relay's brokered callbacks, the native Zero runner, and the management dump of
// a version's Zero database. They share one bring-up so the image digest, the
// readiness rule and the teardown cannot drift apart.
import net from "node:net";

const MYSQL_IMAGE =
  "mirror.gcr.io/library/mysql:8.4@sha256:c831a0f11348d402b43d77453e17d770be2eef356615a2823fe0f5a0d6c8b9af";
const MARIADB_IMAGE =
  "mirror.gcr.io/library/mariadb:11.8@sha256:2439dcd7d14010ecd1ff7a4e1c5abe8e208c34fe35290744deeeaac3569043c3";
// First-boot datadir initialisation dominates this and scales with host load;
// 60s is not enough on a machine already running other stacks. Exported so a
// suite states its beforeAll deadline as this plus its own setup cost.
export const MYSQL_SETUP_TIMEOUT_MS = 300_000;

export type MysqlContainer = {
  /** The docker container name, for `docker exec` against the live server. */
  name: string;
  /** The seeded database's connection URL, as the engines take it. */
  url: string;
  /** Stop this one container without touching another suite's server. */
  stop(): void;
  /**
   * Run SQL in the seeded database. Throws its stderr on failure; returns the
   * server's headerless, tab-separated output, so a caller can assert on it
   * without parsing a table.
   */
  exec(sql: string): string;
  /**
   * Run SQL in its own client session without waiting for it, for a test that
   * needs another connection to hold or wait on a lock. Resolves when the
   * session ends, failed or not.
   */
  session(sql: string): Promise<{ exitCode: number; stdout: string; stderr: string }>;
};

// Every container this process started, so teardown still works when a start
// threw partway through.
const started: string[] = [];

/**
 * Boots a MySQL container with `database` already created and waits until both
 * the server and its published host port answer.
 */
export async function startMysqlContainer(input: {
  /** Names the container, so a leaked one says which suite left it. */
  namePrefix: string;
  database: string;
  rootPassword: string;
  flavor?: "mysql" | "mariadb";
  imagePullPolicy?: "missing" | "never";
  /** Suite setup may reserve a smaller readiness budget for its other work. */
  setupTimeoutMs?: number;
}): Promise<MysqlContainer> {
  const flavor = input.flavor ?? "mysql";
  const image = flavor === "mariadb" ? MARIADB_IMAGE : MYSQL_IMAGE;
  const envPrefix = flavor === "mariadb" ? "MARIADB" : "MYSQL";
  const client = flavor === "mariadb" ? "mariadb" : "mysql";
  const name = `${input.namePrefix}-${Date.now()}-${Math.random().toString(16).slice(2)}`;
  started.push(name);
  const run = Bun.spawnSync({
    cmd: [
      "docker",
      "run",
      "--pull",
      input.imagePullPolicy ?? "missing",
      "-d",
      "--rm",
      "--name",
      name,
      "-e",
      `${envPrefix}_ROOT_PASSWORD=${input.rootPassword}`,
      "-e",
      `${envPrefix}_DATABASE=${input.database}`,
      // Docker picks the host port while it binds it. Choosing a free port
      // first and handing it over races parallel suites for the same port.
      "-p",
      "127.0.0.1::3306",
      // Both images declare `VOLUME /var/lib/mysql`. Without this mount every
      // container leaves an anonymous volume behind, because `docker rm -f`
      // keeps it. A tmpfs data dir never becomes a volume, so no teardown path,
      // including a killed test process, can leak one.
      "--mount",
      "type=tmpfs,destination=/var/lib/mysql",
      image,
    ],
    stdout: "pipe",
    stderr: "pipe",
  });
  if (run.exitCode !== 0) {
    throw new Error(`mysql container failed to start:\n${run.stderr.toString()}`);
  }
  let port: number;
  try {
    await waitForMysql(name, input.rootPassword, flavor, input.setupTimeoutMs);
    port = await waitForHostPort(name);
  } catch (error) {
    const logs = Bun.spawnSync({ cmd: ["docker", "logs", name], stdout: "pipe", stderr: "pipe" });
    removeContainer(name);
    throw new Error(
      `mysql container readiness failed: ${name}\n${logs.stdout.toString()}\n${logs.stderr.toString()}`,
      { cause: error },
    );
  }
  const clientCommand = (sql: string) => [
    "docker",
    "exec",
    name,
    client,
    "-uroot",
    `-p${input.rootPassword}`,
    // Non-ASCII fixture rows travel through this client, so the wire
    // charset is named rather than inherited from the image default.
    "--default-character-set=utf8mb4",
    "-N",
    "-B",
    input.database,
    "-e",
    sql,
  ];
  return {
    name,
    url: `mysql://root:${input.rootPassword}@127.0.0.1:${port}/${input.database}`,
    stop() {
      removeContainer(name);
    },
    exec(sql: string) {
      const result = Bun.spawnSync({ cmd: clientCommand(sql), stdout: "pipe", stderr: "pipe" });
      if (result.exitCode !== 0) {
        throw new Error(`mysql statement failed: ${sql}\n${result.stderr.toString()}`);
      }
      return result.stdout.toString().trim();
    },
    async session(sql: string) {
      const child = Bun.spawn({ cmd: clientCommand(sql), stdout: "pipe", stderr: "pipe" });
      const [exitCode, stdout, stderr] = await Promise.all([
        child.exited,
        new Response(child.stdout).text(),
        new Response(child.stderr).text(),
      ]);
      return { exitCode, stdout: stdout.trim(), stderr };
    },
  };
}

/** Removes containers this process started, optionally scoped to a suite prefix. */
export function stopMysqlContainers(namePrefix?: string): void {
  for (let index = started.length - 1; index >= 0; index -= 1) {
    const name = started[index];
    if (!name || (namePrefix && !name.startsWith(`${namePrefix}-`))) {
      continue;
    }
    removeContainer(name);
  }
}

// Forget a container only once Docker confirms it is gone (`rm -f` also
// succeeds for one that already exited), so a failed removal stays tracked and
// suite teardown can retry it.
function removeContainer(name: string): void {
  if (Bun.spawnSync({ cmd: ["docker", "rm", "-f", name] }).exitCode !== 0) return;
  const index = started.indexOf(name);
  if (index !== -1) started.splice(index, 1);
}

/** The loopback host port Docker published for 3306, or null with Docker's output. */
function publishedPort(container: string, deadline: number) {
  const result = Bun.spawnSync({
    cmd: ["docker", "port", container, "3306/tcp"],
    stdout: "pipe",
    stderr: "pipe",
    // A stalled Docker call must not outlive the readiness deadline.
    timeout: Math.min(5_000, Math.max(1, deadline - Date.now())),
    killSignal: "SIGKILL",
  });
  const output = result.stdout.toString();
  const port = Number(/^127\.0\.0\.1:(\d+)$/m.exec(output)?.[1]);
  if (result.exitCode !== 0 || !Number.isInteger(port) || port <= 0) {
    return { port: null, output: `${output}${result.stderr.toString()}` };
  }
  return { port, output };
}

async function waitForMysql(
  container: string,
  rootPassword: string,
  flavor: "mysql" | "mariadb",
  setupTimeoutMs = MYSQL_SETUP_TIMEOUT_MS,
): Promise<void> {
  const admin = flavor === "mariadb" ? "mariadb-admin" : "mysqladmin";
  const deadline = Date.now() + setupTimeoutMs;
  for (;;) {
    const ping = Bun.spawnSync({
      cmd: [
        "docker",
        "exec",
        container,
        admin,
        "ping",
        "-h",
        "127.0.0.1",
        "-uroot",
        `-p${rootPassword}`,
        "--silent",
        "--connect-timeout=2",
      ],
      stdout: "pipe",
      stderr: "pipe",
      // A stalled handshake or Docker exec must not consume the suite's setup
      // budget in one probe. The client deadline also stops it inside Docker.
      timeout: Math.min(5_000, Math.max(1, deadline - Date.now())),
      killSignal: "SIGKILL",
    });
    if (ping.exitCode === 0) {
      return;
    }
    if (Date.now() > deadline) {
      throw new Error(`mysql container did not become ready:\n${ping.stderr.toString()}`);
    }
    // oxlint-disable-next-line eslint/no-await-in-loop -- readiness is a sequential poll of one server, not parallel work
    await new Promise((resolve) => setTimeout(resolve, 500));
  }
}

/**
 * Waits until Docker reports the published host port and it accepts a
 * connection. A transient `docker port` failure is retried like a refused
 * connection rather than failing the bring-up.
 */
async function waitForHostPort(container: string): Promise<number> {
  const deadline = Date.now() + 20_000;
  for (;;) {
    const { port, output } = publishedPort(container, deadline);
    // oxlint-disable-next-line eslint/no-await-in-loop -- each probe must finish before deciding whether to retry
    if (port !== null && (await connects(port))) {
      return port;
    }
    if (Date.now() > deadline) {
      throw new Error(
        port === null
          ? `mysql container has no published host port: ${container}\n${output}`
          : `mysql host port did not become ready: 127.0.0.1:${port}`,
      );
    }
    // oxlint-disable-next-line eslint/no-await-in-loop -- retry delay belongs to the sequential readiness poll
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
}

function connects(port: number): Promise<boolean> {
  return new Promise<boolean>((resolve) => {
    const socket = net.createConnection({ host: "127.0.0.1", port });
    socket.once("connect", () => {
      socket.destroy();
      resolve(true);
    });
    socket.once("error", () => {
      socket.destroy();
      resolve(false);
    });
    socket.setTimeout(500, () => {
      socket.destroy();
      resolve(false);
    });
  });
}
