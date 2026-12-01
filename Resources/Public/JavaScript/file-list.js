/* global document, window */
/**
 * On the file list: works on conversions in progress (a video's MP4, a document's PDF, a photo
 * that took longer than its upload waited) while the list is open, and says when each is ready.
 * It asks once when the list opens and again after each upload; nothing more when nothing runs.
 */
import Notification from '@typo3/backend/notification.js';
import ImmediateAction from '@typo3/backend/action-button/immediate-action.js';
import { format, label, watch } from '@converter-studio/converter-studio/jobs.js';

let watching = false;

function check() {
  if (watching) return;
  watching = true;
  watch({
    all: true,
    onChange(job) {
      const reload = {
        label: label('js.reload', 'Reload the list'),
        action: new ImmediateAction(() => window.location.reload()),
      };
      if (job.done) {
        Notification.success(
          'Converter Studio',
          format(label('js.done', '%1$s is ready: %2$s'), job.fileName, job.resultName),
          0,
          [reload],
        );
      } else if (job.failed) {
        Notification.error(
          'Converter Studio',
          format(label('js.failed', '%1$s could not be converted: %2$s'), job.fileName, job.error),
          0,
        );
      } else if (job.quoted) {
        Notification.warning(
          'Converter Studio',
          format(
            label('js.quoted', 'Converting %1$s costs %2$d credits.'),
            job.fileName,
            job.credits,
          ),
          0,
        );
      }
    },
    onIdle() {
      watching = false;
    },
  });
}

// After uploads: TYPO3 14 tells the document when the uploader's queue is done; TYPO3 13 only
// tells its upload button (an event that does not bubble, heard in the capture phase).
const afterUpload = () => window.setTimeout(check, 500);
document.addEventListener('typo3:drag-uploader:upload-finished', afterUpload);
document.addEventListener('uploadSuccess', afterUpload, true);
check();
