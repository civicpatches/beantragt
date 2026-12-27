// PDF/A-2b and PDF/UA-1 creation (Gotenberg, LibreOffice route) and validation
// (veraPDF-rest).
//
// Both upstreams sit in an internal network that only docgen can reach.
// docgen never forwards URLs: Gotenberg receives the sanitized DOCX as a
// multipart upload, veraPDF receives the PDF as a multipart upload on
// /api/validate/2b and /api/validate/ua1. The URL-fetching veraPDF route (/api/validate/url/{id})
// must never be used.

import { overloaded, tooLarge, upstreamFailure } from './errors.js';

const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
export const PDFA_PROFILE = '2b';
export const PDFUA_PROFILE = 'ua1';
const PROFILE_NAMES = { [PDFA_PROFILE]: 'PDF/A-2b ', [PDFUA_PROFILE]: 'PDF/UA-1 ' };
const GOTENBERG_PDFA = 'PDF/A-2b';
const GOTENBERG_PDFUA = 'PDF/UA-1';
const MAX_REPORTED_CLAUSES = 5;
// For the whole PDF/UA-1 attempt. With the default timeouts of one conversion
// (70 s) and one check (120 s) a call stays below the 210 s Drupal waits.
const ACCESSIBLE_EXPORT_BUDGET_MS = 15_000;

async function readCapped(response, maxBytes, code, message) {
  const declared = Number(response.headers.get('content-length') ?? '');
  if (Number.isFinite(declared) && declared > maxBytes) {
    await response.body?.cancel();
    throw tooLarge(code, message, { maxBytes });
  }
  if (!response.body) {
    return Buffer.alloc(0);
  }
  const chunks = [];
  let total = 0;
  for await (const chunk of response.body) {
    total += chunk.length;
    if (total > maxBytes) {
      throw tooLarge(code, message, { maxBytes });
    }
    chunks.push(chunk);
  }
  return Buffer.concat(chunks, total);
}

function earliest(timeoutMs, signal) {
  const timeout = AbortSignal.timeout(timeoutMs);
  return signal ? AbortSignal.any([timeout, signal]) : timeout;
}

function basicAuth(username, password) {
  return `Basic ${Buffer.from(`${username}:${password}`, 'utf8').toString('base64')}`;
}

/**
 * Converts a sanitized DOCX into PDF/A-2b through Gotenberg.
 *
 * @param {object} [options]
 * @param {boolean} [options.pdfua] Also export as PDF/UA-1. LibreOffice writes
 *   the PDF/UA identifier without checking the document.
 * @param {AbortSignal} [options.signal] Ends the call early.
 * @param {string} [options.traceId] docgen request id, sent as Gotenberg-Trace
 *   so Gotenberg's log lines carry the same id as docgen's.
 */
export async function convertToPdfA(docx, config, fetchImpl = fetch, options = {}) {
  const form = new FormData();
  form.append('files', new Blob([docx], { type: DOCX_MIME }), 'document.docx');
  form.append('nativePdfa', GOTENBERG_PDFA);
  if (options.pdfua) {
    form.append('nativePdfua', GOTENBERG_PDFUA);
  }

  const headers = { Authorization: basicAuth(config.gotenberg.username, config.gotenberg.password) };
  if (options.traceId) {
    headers['Gotenberg-Trace'] = options.traceId;
  }
  let response;
  try {
    response = await fetchImpl(`${config.gotenberg.baseUrl}/forms/libreoffice/convert`, {
      method: 'POST',
      headers,
      body: form,
      signal: earliest(config.gotenberg.timeoutMs, options.signal),
    });
  } catch {
    throw upstreamFailure('converter_unavailable', 'The PDF converter is not reachable.');
  }
  if (response.status === 503 || response.status === 429) {
    // Gotenberg's LibreOffice queue is full (--libreoffice-max-queue-size),
    // e.g. while a start-first rollout briefly runs two docgen tasks. That is
    // a wait, not a document error: Drupal retries after Retry-After.
    await response.body?.cancel();
    throw overloaded(503, 'docgen_busy', 'The PDF converter queue is full, retry later.', config.retryAfterSeconds ?? 5);
  }
  if (!response.ok) {
    await response.body?.cancel();
    throw upstreamFailure('converter_failed', 'The PDF converter rejected the document.', { status: response.status });
  }
  const pdf = await readCapped(response, config.limits.maxPdfBytes, 'pdf_too_large', 'The converted PDF exceeds the allowed size.');
  if (pdf.subarray(0, 5).toString('latin1') !== '%PDF-') {
    throw upstreamFailure('converter_failed', 'The PDF converter returned no PDF.');
  }
  return pdf;
}

/**
 * Maps a veraPDF-rest JSON report onto the docgen validation contract.
 */
export function summarizeVeraPdfReport(report, profile = PDFA_PROFILE) {
  const job = report?.report?.jobs?.[0];
  const result = job?.validationResult?.[0];
  if (!result) {
    const exception = job?.taskException;
    const kind = typeof exception?.type === 'string' ? exception.type : 'UNKNOWN';
    return {
      profile,
      compliant: false,
      failedRules: 0,
      failedChecks: 0,
      summary: `veraPDF could not validate the file (${kind}).`,
    };
  }
  const details = result.details ?? {};
  const failedRules = Number.isSafeInteger(details.failedRules) ? details.failedRules : 0;
  const failedChecks = Number.isSafeInteger(details.failedChecks) ? details.failedChecks : 0;
  const profileMatches = typeof result.profileName === 'string' && result.profileName.startsWith(PROFILE_NAMES[profile]);
  const compliant = result.compliant === true
    && result.jobEndStatus === 'normal'
    && profileMatches
    && failedRules === 0
    && failedChecks === 0;

  let summary = typeof result.statement === 'string' ? result.statement : '';
  if (!profileMatches) {
    summary = `Unexpected validation profile. ${summary}`.trim();
  }
  const clauses = (details.ruleSummaries ?? [])
    .filter(rule => rule?.status === 'failed' || rule?.ruleStatus === 'FAILED')
    .slice(0, MAX_REPORTED_CLAUSES)
    .map(rule => `${rule.clause}-${rule.testNumber}`);
  if (clauses.length > 0) {
    summary = `${summary} Failed clauses: ${clauses.join(', ')}${failedRules > clauses.length ? ', ...' : ''}.`;
  }
  return { profile, compliant, failedRules, failedChecks, summary };
}

/**
 * Validates a PDF against one profile with veraPDF-rest.
 */
export async function validatePdf(pdf, profile, config, fetchImpl = fetch, signal = undefined) {
  const form = new FormData();
  form.append('file', new Blob([pdf], { type: 'application/pdf' }), 'document.pdf');

  let response;
  try {
    response = await fetchImpl(`${config.verapdf.baseUrl}/api/validate/${profile}`, {
      method: 'POST',
      headers: { Accept: 'application/json' },
      body: form,
      signal: earliest(config.verapdf.timeoutMs, signal),
    });
  } catch {
    throw upstreamFailure('validator_unavailable', 'The PDF/A validator is not reachable.');
  }
  if (!response.ok) {
    await response.body?.cancel();
    throw upstreamFailure('validator_failed', 'The PDF/A validator failed.', { status: response.status });
  }
  const raw = await readCapped(response, 16 * 1024 * 1024, 'validator_failed', 'The PDF/A validator report is too large.');
  let report;
  try {
    report = JSON.parse(raw.toString('utf8'));
  } catch {
    throw upstreamFailure('validator_failed', 'The PDF/A validator returned no JSON report.');
  }
  return summarizeVeraPdfReport(report, profile);
}

function notAccessible(summary) {
  return { profile: PDFUA_PROFILE, compliant: false, failedRules: 0, failedChecks: 0, summary };
}

/**
 * Exports PDF/UA-1 and has veraPDF confirm both profiles.
 *
 * @returns {Promise<{ pdf?: Buffer, validation?: object, accessibility: object }>}
 *   Without `pdf` when the document is not accessible.
 */
async function exportAccessible(docx, config, fetchImpl, { signal, traceId }) {
  const pdf = await convertToPdfA(docx, config, fetchImpl, { pdfua: true, signal, traceId });
  const accessibility = await validatePdf(pdf, PDFUA_PROFILE, config, fetchImpl, signal);
  if (!accessibility.compliant) {
    return { accessibility };
  }
  const validation = await validatePdf(pdf, PDFA_PROFILE, config, fetchImpl, signal);
  return validation.compliant
    ? { pdf, validation, accessibility }
    : { accessibility: notAccessible('The PDF/UA-1 export is not PDF/A-2b compliant.') };
}

/**
 * Converts a sanitized DOCX and validates the PDF.
 *
 * A titled document is exported as PDF/UA-1 first. That PDF is used only when
 * veraPDF confirms both profiles, so no document claims an accessibility it
 * lacks (an image without a description, a skipped heading level). In every
 * other case, an error or a used-up budget included, the document is exported
 * without the claim. Release depends on PDF/A-2b (`validation`) alone;
 * `accessibility` is information. A failed attempt is logged: the call itself
 * succeeds, so nothing else would show that no document gets the claim.
 *
 * @param {object} options
 * @param {boolean} options.titled Whether the document has a title.
 * @param {number} [options.budgetMs] Time for the PDF/UA-1 attempt.
 * @param {string} [options.traceId] See convertToPdfA().
 * @param {(line: object) => void} [options.log] Receives one log line.
 */
export async function finalizeDocument(docx, config, fetchImpl, options) {
  const { titled, budgetMs = ACCESSIBLE_EXPORT_BUDGET_MS, traceId, log = () => {} } = options;
  let accessibility = notAccessible('Not checked: the document has no title.');
  if (titled) {
    const signal = AbortSignal.timeout(budgetMs);
    try {
      const result = await exportAccessible(docx, config, fetchImpl, { signal, traceId });
      if (result.pdf) {
        return result;
      }
      accessibility = result.accessibility;
    } catch (error) {
      // An outage fails the plain conversion below too, with its own error.
      const code = typeof error?.code === 'string' ? error.code : 'internal_error';
      const reason = signal.aborted ? 'budget_exceeded' : code;
      log({ level: 'warn', msg: 'PDF/UA-1 export failed, plain PDF/A-2b used', requestId: traceId, reason });
      accessibility = notAccessible(`Not checked: the PDF/UA-1 export failed (${reason}).`);
    }
  }
  const pdf = await convertToPdfA(docx, config, fetchImpl, { traceId });
  return { pdf, validation: await validatePdf(pdf, PDFA_PROFILE, config, fetchImpl), accessibility };
}

async function probe(url, init, timeoutMs, fetchImpl) {
  try {
    const response = await fetchImpl(url, { ...init, signal: AbortSignal.timeout(timeoutMs) });
    await response.body?.cancel();
    return response.ok ? 'ok' : 'error';
  } catch {
    return 'unreachable';
  }
}

export async function upstreamHealth(config, fetchImpl = fetch) {
  const [gotenberg, verapdf] = await Promise.all([
    probe(`${config.gotenberg.baseUrl}/health`, { method: 'GET' }, config.healthTimeoutMs, fetchImpl),
    probe(`${config.verapdf.baseUrl}/api/info`, { method: 'GET', headers: { Accept: 'application/json' } }, config.healthTimeoutMs, fetchImpl),
  ]);
  return { gotenberg, verapdf };
}
