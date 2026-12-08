/**
 * The code-mode sandbox (MCP `execute_code`). PHP starts this script with `node`, sends one job
 * line on stdin, and answers each operation call the script asks for. The agent's code runs in
 * QuickJS compiled to WebAssembly: plain ECMAScript, with no require, import, fetch, timers,
 * filesystem or process. Its only way out is `api.<tool>(input)`, which this script turns into a
 * `call` line for PHP; PHP runs the read as the caller and writes the result back.
 *
 * Protocol (one JSON object per line):
 *   PHP → runner   {"code", "operations": [{"name", "tool"}], "limits": {"cpu_ms", "memory_bytes", "max_log_bytes"}}
 *   runner → PHP   {"type": "call", "name", "input"}
 *   PHP → runner   {"ok": true, "result"} | {"ok": false, "error"}
 *   runner → PHP   {"type": "done", "ok": true, "result": <JSON text or null>, "logs", "logs_truncated"}
 *                | {"type": "done", "ok": false, "error", "logs", "logs_truncated"}
 *
 * Built by `pnpm run build:sandbox` (vite.sandbox.config.ts) into resources/sandbox/dist/runner.mjs,
 * one file with the WebAssembly inlined, which the deploy ships under resources/.
 */
import { readSync, writeSync } from 'node:fs';
import { StringDecoder } from 'node:string_decoder';

import baseVariant from '@jitl/quickjs-singlefile-mjs-release-sync';
import { newQuickJSWASMModuleFromVariant, newVariant, type QuickJSContext, type QuickJSHandle } from 'quickjs-emscripten-core';

interface Job {
  code: string;
  operations: { name: string; tool: string }[];
  limits: { cpu_ms: number; memory_bytes: number; max_log_bytes: number };
}

type Reply = { ok: true; result: unknown } | { ok: false; error: string };

const decoder = new StringDecoder('utf8');
const chunk = Buffer.alloc(65_536);
let pending = '';

function readLine(): string {
  for (;;) {
    const newline = pending.indexOf('\n');
    if (newline >= 0) {
      const line = pending.slice(0, newline);
      pending = pending.slice(newline + 1);
      return line;
    }
    let read: number;
    try {
      read = readSync(0, chunk, 0, chunk.length, null);
    } catch (error) {
      if ((error as NodeJS.ErrnoException).code === 'EAGAIN') continue;
      throw error;
    }
    if (read === 0) throw new Error('The host closed the connection.');
    pending += decoder.write(chunk.subarray(0, read));
  }
}

function send(message: object): void {
  const text = JSON.stringify(message) + '\n';
  const bytes = Buffer.from(text, 'utf8');
  let offset = 0;
  while (offset < bytes.length) {
    try {
      offset += writeSync(1, bytes, offset);
    } catch (error) {
      if ((error as NodeJS.ErrnoException).code !== 'EAGAIN') throw error;
    }
  }
}

/**
 * An agent may send a function body, or a single expression: Cloudflare's examples send an async
 * arrow function, which is called. Whether the code is one expression is decided by compiling it
 * as one, not by its first words: `async function helper() {} return await helper();` is a body.
 */
function wrap(vm: QuickJSContext, code: string): string {
  const probe = vm.evalCode(`(async () => (\n${code}\n))`, 'probe.js', { compileOnly: true });
  const expression = probe.error === undefined;
  (probe.error ?? probe.value).dispose();
  const body = expression ? `const __value = (\n${code}\n);\nreturn await (typeof __value === 'function' ? __value() : __value);` : code;

  return `(async () => {\n  const __result = await (async () => {\n${body}\n  })();\n  return __result === undefined ? undefined : JSON.stringify(__result);\n})()`;
}

const PRELUDE = `
(() => {
  const call = globalThis.__call, log = globalThis.__log, operations = globalThis.__operations;
  delete globalThis.__call; delete globalThis.__log; delete globalThis.__operations;
  const text = (value) => {
    if (typeof value === 'string') return value;
    try { const json = JSON.stringify(value); return json === undefined ? String(value) : json; } catch { return String(value); }
  };
  const write = (...values) => log(values.map(text).join(' '));
  globalThis.console = Object.freeze({ log: write, info: write, warn: write, error: write, debug: write });
  const run = async (name, input) => JSON.parse(call(String(name), JSON.stringify(input === undefined ? {} : input)));
  const api = {};
  for (const { name, tool } of JSON.parse(operations)) api[tool] = (input) => run(name, input);
  api.call = run;
  globalThis.api = Object.freeze(api);
})();
`;

function errorText(vm: QuickJSContext, handle: QuickJSHandle): string {
  const dumped: unknown = vm.dump(handle);
  if (dumped && typeof dumped === 'object') {
    const { name, message } = dumped as { name?: unknown; message?: unknown };
    if (name === 'InternalError' && message === 'interrupted') return 'The code ran past its time limit.';
    if (typeof message === 'string') return `${typeof name === 'string' ? name : 'Error'}: ${message}`;
  }

  return String(dumped);
}

async function main(): Promise<void> {
  const job = JSON.parse(readLine()) as Job;
  const logs: string[] = [];
  let logBytes = 0;
  let logsTruncated = false;

  // The memory cap is the WebAssembly memory itself: it cannot grow past memory_bytes, so an
  // allocation past it fails inside QuickJS as "out of memory". QuickJS's own memoryLimitBytes
  // is not enough on this build: it counts allocations rather than their size (a loop of large
  // arrays reached 1.6 GB under a 16 MB "limit"), so it stays only as a second check.
  const page = 65_536;
  const pages = Math.max(256, Math.ceil(job.limits.memory_bytes / page));
  const variant = newVariant(baseVariant, { wasmMemory: new WebAssembly.Memory({ initial: 256, maximum: pages }) });
  const QuickJS = await newQuickJSWASMModuleFromVariant(variant);
  // CPU time inside the sandbox only: time spent waiting on PHP for an operation moves the deadline.
  let deadline = Date.now() + job.limits.cpu_ms;
  const runtime = QuickJS.newRuntime({
    memoryLimitBytes: job.limits.memory_bytes,
    maxStackSizeBytes: 256 * 1024,
    interruptHandler: () => Date.now() > deadline,
  });
  const vm = runtime.newContext();

  const finish = (message: object): void => send({ type: 'done', ...message, logs, logs_truncated: logsTruncated });

  const callFn = vm.newFunction('__call', (nameHandle, inputHandle) => {
    const started = Date.now();
    try {
      send({ type: 'call', name: vm.getString(nameHandle), input: JSON.parse(vm.getString(inputHandle)) as unknown });
      const reply = JSON.parse(readLine()) as Reply;
      if (reply.ok) return vm.newString(JSON.stringify(reply.result));

      return { error: vm.newError(reply.error) };
    } finally {
      deadline += Date.now() - started;
    }
  });
  vm.setProp(vm.global, '__call', callFn);
  callFn.dispose();

  const logFn = vm.newFunction('__log', (lineHandle) => {
    const line = vm.getString(lineHandle);
    if (logsTruncated) return;
    // Each entry also pays for its quotes and comma, so a loop of empty console.log() calls is
    // bounded too (at most max_log_bytes / 4 entries).
    const size = Buffer.byteLength(line, 'utf8') + 4;
    if (logBytes + size > job.limits.max_log_bytes) {
      logsTruncated = true;
      return;
    }
    logBytes += size;
    logs.push(line);
  });
  vm.setProp(vm.global, '__log', logFn);
  logFn.dispose();

  const operations = vm.newString(JSON.stringify(job.operations));
  vm.setProp(vm.global, '__operations', operations);
  operations.dispose();
  vm.unwrapResult(vm.evalCode(PRELUDE, 'prelude.js')).dispose();

  const evaluated = vm.evalCode(wrap(vm, job.code), 'agent.js');
  if (evaluated.error) {
    finish({ ok: false, error: errorText(vm, evaluated.error) });
    evaluated.error.dispose();
    return;
  }

  const promise = evaluated.value;
  for (let guard = 0; guard < 100_000; guard++) {
    const jobs = runtime.executePendingJobs();
    if (jobs.error) {
      finish({ ok: false, error: errorText(vm, jobs.error) });
      jobs.error.dispose();
      return;
    }
    if (jobs.value === 0) break;
  }

  const state = vm.getPromiseState(promise);
  promise.dispose();
  if (state.type === 'pending') {
    finish({ ok: false, error: 'The code awaited something that never settles. Only api.* calls return promises here.' });
  } else if (state.type === 'rejected') {
    finish({ ok: false, error: errorText(vm, state.error) });
    state.error.dispose();
  } else {
    const result: unknown = vm.dump(state.value);
    state.value.dispose();
    finish({ ok: true, result: typeof result === 'string' ? result : null });
  }
}

main().then(
  () => process.exit(0),
  (error: unknown) => {
    // Recursion deep enough to exhaust node's own stack before QuickJS's check is still the code's fault.
    const message = error instanceof RangeError ? 'InternalError: stack overflow' : `The sandbox failed: ${error instanceof Error ? error.message : String(error)}`;
    send({ type: 'done', ok: false, error: message, logs: [], logs_truncated: false });
    process.exit(1);
  },
);
