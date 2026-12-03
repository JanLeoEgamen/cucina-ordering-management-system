import { confirmDialog } from '../ui/confirm-dialog';
import { forgetChanges } from '../ui/unsaved-guard';

// Ask before sending or cancelling, then post the form once.
const start = () => {
    document.querySelectorAll('form[data-announcement-confirm]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();

            const { confirmTitle: title, confirmText: text, confirmYes: yes, confirmNo: no } = form.dataset;

            if (!(await confirmDialog({ title, text, yes, no }))) {
                return;
            }

            form.querySelector('[type="submit"]').disabled = true;
            // submit() does not fire this event again.
            forgetChanges(form);
            form.submit();
        });
    });

    // After a refused save, tick the roles / companies that were picked.
    const form = document.getElementById('announcement-form');

    ['role_ids', 'company_ids'].forEach((field) => {
        const picked = JSON.parse(form?.getAttribute('data-old-' + field) || '[]');
        const boxes = [...(form?.querySelectorAll('input[name="' + field + '[]"]') ?? [])];

        boxes.forEach((box) => {
            box.checked = picked.includes(Number(box.value));
        });
        boxes[0]?.dispatchEvent(new Event('change', { bubbles: true }));
    });
};

export default start;
