/* global document, window, Element, TYPO3 */
/**
 * Media > Converter Studio: the buttons of the conversions table (approve, retry, remove), and
 * working on conversions while the page is open (the page reloads when one finishes).
 */
import Modal from '@typo3/backend/modal.js';
import Notification from '@typo3/backend/notification.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import { act, errorOf, format, label, watch } from '@converter-studio/converter-studio/jobs.js';

async function run(uid, action) {
  try {
    await act(uid, action);
    window.location.reload();
  } catch (error) {
    Notification.error(
      'Converter Studio',
      (await errorOf(error)) || label('js.error', 'Something went wrong.'),
    );
  }
}

function confirmFirst(text, severity, onConfirm) {
  Modal.confirm('Converter Studio', text, severity, [
    {
      text: TYPO3?.lang?.['button.cancel'] ?? 'Cancel',
      btnClass: 'btn-default',
      trigger: (_event, modal) => modal.hideModal(),
    },
    {
      text: 'OK',
      btnClass: 'btn-primary',
      active: true,
      trigger: (_event, modal) => {
        modal.hideModal();
        onConfirm();
      },
    },
  ]);
}

document.addEventListener('click', (event) => {
  const button =
    event.target instanceof Element ? event.target.closest('[data-converter-studio-action]') : null;
  if (!button) return;
  event.preventDefault();
  const { converterStudioAction: action, uid, credits } = button.dataset;
  if (action === 'approve') {
    confirmFirst(
      format(label('js.approveConfirm', 'Go ahead? It costs %d credits.'), credits),
      SeverityEnum.warning,
      () => run(uid, action),
    );
  } else if (action === 'remove') {
    confirmFirst(label('js.removeConfirm', 'Remove this entry?'), SeverityEnum.notice, () =>
      run(uid, action),
    );
  } else {
    run(uid, action);
  }
});

const panel = document.querySelector('[data-converter-studio-module]');
if (panel && Number(panel.dataset.active) > 0) {
  const active = [...document.querySelectorAll('tr[data-job]')]
    .filter((row) => ['queued', 'uploading', 'converting'].includes(row.dataset.status))
    .map((row) => Number(row.dataset.job));
  let changed = false;
  watch({
    jobs: active,
    all: true,
    onChange(job) {
      if (!job.active) changed = true;
    },
    onIdle({ failed }) {
      if (!failed && (changed || active.length > 0)) window.location.reload();
    },
  });
}
