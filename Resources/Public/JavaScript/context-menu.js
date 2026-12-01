/* global document */
/**
 * "Convert with Converter Studio…" in a file's context menu: asks for the format (and whether the
 * result replaces the original or goes next to it), starts the conversion and says when it is
 * ready. Runs in the backend's main window, so it keeps watching while the editor works on.
 */
import Modal from '@typo3/backend/modal.js';
import Notification from '@typo3/backend/notification.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import ImmediateAction from '@typo3/backend/action-button/immediate-action.js';
import Viewport from '@typo3/backend/viewport.js';
import { errorOf, format, start, targets, watch } from '@converter-studio/converter-studio/jobs.js';

function element(tag, attributes = {}, ...children) {
  const node = document.createElement(tag);
  for (const [name, value] of Object.entries(attributes)) {
    if (value === false || value === null || value === undefined) continue;
    if (name === 'className') node.className = value;
    else node.setAttribute(name, value === true ? '' : String(value));
  }
  node.append(...children.filter((child) => child !== null && child !== undefined));
  return node;
}

function dialog(data) {
  const { labels } = data;
  const select = element('select', { className: 'form-select', id: 'converter-studio-target' });
  for (const target of data.targets) {
    select.append(element('option', { value: target.id }, `${target.name} (.${target.extension})`));
  }
  const copy = element('input', {
    type: 'radio',
    className: 'form-check-input',
    name: 'converter-studio-mode',
    id: 'converter-studio-copy',
    value: 'sibling',
    checked: data.canAddCopy,
    disabled: !data.canAddCopy,
  });
  const replace = element('input', {
    type: 'radio',
    className: 'form-check-input',
    name: 'converter-studio-mode',
    id: 'converter-studio-replace',
    value: 'replace',
    checked: !data.canAddCopy && data.canReplace,
  });
  const updateReplace = () => {
    const allowed = data.canReplace && data.imageTargets.includes(select.value);
    replace.disabled = !allowed;
    if (!allowed && replace.checked) {
      replace.checked = false;
      copy.checked = data.canAddCopy;
    }
  };
  select.addEventListener('change', updateReplace);
  updateReplace();

  const form = element(
    'form',
    {},
    element(
      'p',
      {},
      element('strong', {}, data.file.name),
      data.file.format ? ` (${data.file.format})` : '',
    ),
    element(
      'div',
      { className: 'form-group mb-3' },
      element(
        'label',
        { className: 'form-label', for: 'converter-studio-target' },
        labels['dialog.format'],
      ),
      select,
    ),
    element(
      'fieldset',
      { className: 'form-group mb-3' },
      element('legend', { className: 'form-label fs-6' }, labels['dialog.where']),
      element(
        'div',
        { className: 'form-check' },
        copy,
        element(
          'label',
          { className: 'form-check-label', for: 'converter-studio-copy' },
          labels['dialog.copy'],
        ),
      ),
      element(
        'div',
        { className: 'form-check' },
        replace,
        element(
          'label',
          { className: 'form-check-label', for: 'converter-studio-replace' },
          labels['dialog.replace'],
          element('br'),
          element('small', { className: 'text-body-secondary' }, labels['dialog.replaceHelp']),
        ),
      ),
    ),
    element(
      'p',
      { className: 'text-body-secondary mb-0' },
      element('small', {}, labels['dialog.credits']),
    ),
  );
  form.addEventListener('submit', (event) => event.preventDefault());
  return {
    form,
    choice: () => ({ to: select.value, mode: replace.checked ? 'replace' : 'sibling' }),
    ready: () => Boolean(select.value) && (copy.checked || replace.checked),
  };
}

function follow(uid, labels) {
  watch({
    jobs: [uid],
    onChange(job) {
      const reload = {
        label: labels['notify.reload'],
        action: new ImmediateAction(() => Viewport.ContentContainer.refresh()),
      };
      if (job.done) {
        Notification.success(
          'Converter Studio',
          format(labels['notify.done'], job.fileName, job.resultName),
          0,
          [reload],
        );
      } else if (job.failed) {
        Notification.error(
          'Converter Studio',
          format(labels['notify.failed'], job.fileName, job.error),
          0,
        );
      } else if (job.quoted) {
        Notification.warning(
          'Converter Studio',
          format(labels['notify.quoted'], job.fileName, job.credits),
          0,
        );
      }
    },
  });
}

class ContextMenuActions {
  static async convert(table, uid, dataset) {
    const file = dataset?.file || uid;
    let data;
    try {
      data = await targets(file);
    } catch (error) {
      Notification.error(
        'Converter Studio',
        (await errorOf(error)) || 'Converter Studio could not be reached.',
      );
      return;
    }
    const { labels } = data;
    const view = dialog(data);
    Modal.advanced({
      title: format(labels['dialog.title'], data.file.name),
      content: view.form,
      severity: SeverityEnum.notice,
      size: Modal.sizes.small,
      buttons: [
        {
          text: labels['dialog.cancel'],
          btnClass: 'btn-default',
          name: 'cancel',
          trigger: (_event, modal) => modal.hideModal(),
        },
        {
          text: labels['dialog.convert'],
          btnClass: 'btn-primary',
          name: 'convert',
          active: true,
          trigger: async (_event, modal) => {
            if (!view.ready()) return;
            const { to, mode } = view.choice();
            modal.hideModal();
            try {
              const result = await start(file, to, mode);
              Notification.info(
                'Converter Studio',
                format(labels['notify.started'], data.file.name),
                5,
              );
              follow(result.job.uid, labels);
            } catch (error) {
              Notification.error(
                'Converter Studio',
                (await errorOf(error)) || labels['error.generic'],
              );
            }
          },
        },
      ],
    });
  }
}

export default ContextMenuActions;
