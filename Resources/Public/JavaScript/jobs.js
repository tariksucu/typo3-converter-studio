/* global TYPO3 */
/**
 * Shared by the context menu, the file list and the module: the backend's calls and watching
 * conversions until they finish. Plain ES module, no build step (TYPO3 v13 and v14).
 */
import AjaxRequest from '@typo3/core/ajax/ajax-request.js';

/** "%1$s is ready: %2$s" with arguments, like the server's sprintf(). */
export function format(text, ...args) {
  let next = 0;
  return String(text ?? '').replace(/%(?:(\d+)\$)?[sd]/g, (_match, position) =>
    String(args[position ? Number(position) - 1 : next++] ?? ''),
  );
}

/** A label of this extension loaded into TYPO3.lang (keys "js.…"), or the fallback. */
export function label(key, fallback = '') {
  return TYPO3?.lang?.[key] ?? fallback;
}

function url(route) {
  const address = TYPO3?.settings?.ajaxUrls?.[route];
  if (!address) {
    throw new Error(`Converter Studio: the backend route ${route} is not available.`);
  }
  return address;
}

/** The error text a failed call sent, if any. */
export async function errorOf(error) {
  try {
    const body = await error.resolve();
    return typeof body?.error === 'string' ? body.error : '';
  } catch {
    return '';
  }
}

export async function targets(file) {
  const response = await new AjaxRequest(url('converterstudio_targets'))
    .withQueryArguments({ file })
    .get();
  return response.resolve();
}

export async function start(file, to, mode) {
  const response = await new AjaxRequest(url('converterstudio_start')).post({ file, to, mode });
  return response.resolve();
}

export async function status(jobs, all = false) {
  const response = await new AjaxRequest(url('converterstudio_status')).post({
    jobs: jobs.join(','),
    all: all ? '1' : '',
  });
  return response.resolve();
}

export async function act(uid, action) {
  const response = await new AjaxRequest(url('converterstudio_job')).post({ uid, action });
  return response.resolve();
}

/**
 * Asks for the state of conversions until none is left in progress (each call also works on
 * them for a few seconds). onChange gets every job whose status changed; onIdle runs at the end
 * ({ failed: true } when the backend could not be reached several times).
 */
export function watch({ jobs = [], all = false, onChange = () => {}, onIdle = () => {} }) {
  const known = new Map(jobs.map((uid) => [Number(uid), '']));
  let failures = 0;
  const round = async () => {
    let data;
    try {
      data = await status([...known.keys()], all);
      failures = 0;
    } catch {
      failures++;
      if (failures > 5) {
        onIdle({ failed: true });
        return;
      }
      setTimeout(round, 5000 * failures);
      return;
    }
    for (const job of data.jobs ?? []) {
      const before = known.get(job.uid);
      if (before === job.status) continue;
      known.set(job.uid, job.status);
      // A job seen for the first time is reported once it is finished: the backend only lists
      // unfinished ones (and those asked for), so it finished during this very call.
      if (!job.active || (before !== undefined && before !== '')) onChange(job);
    }
    if ((data.active ?? 0) > 0) {
      setTimeout(round, 1500);
    } else {
      onIdle({ failed: false });
    }
  };
  round();
}
