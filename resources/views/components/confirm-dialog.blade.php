<dialog id="confirm-dialog" class="w-[92%] max-w-sm rounded-2xl p-0 shadow-xl backdrop:bg-black/40">
    <div class="p-6">
        <div class="flex items-start gap-4">
            <span id="confirm-dialog-icon"
                class="w-11 h-11 shrink-0 rounded-full bg-red-50 text-red-600 flex items-center justify-center text-xl">
                <i class="ti ti-help"></i>
            </span>
            <div>
                <h2 id="confirm-dialog-title" class="text-lg font-semibold text-[#12332d]">Are you sure?</h2>
                <p id="confirm-dialog-text" class="mt-1 text-sm text-gray-500"></p>
            </div>
        </div>

        <div class="mt-6 flex justify-end gap-3">
            <button type="button" autofocus id="confirm-dialog-cancel"
                class="rounded-lg border border-gray-200 bg-white px-5 py-2.5 text-sm font-semibold text-[#12332d] hover:bg-gray-50">
                Cancel
            </button>
            <button type="button" id="confirm-dialog-ok"
                class="rounded-lg bg-red-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-red-700">
                Yes, continue
            </button>
        </div>
    </div>
</dialog>

<script>
    (function() {
        var dialog = document.getElementById('confirm-dialog');
        if (!dialog || dialog.dataset.ready) return;
        dialog.dataset.ready = '1';

        var iconWrap = document.getElementById('confirm-dialog-icon');
        var titleEl = document.getElementById('confirm-dialog-title');
        var textEl = document.getElementById('confirm-dialog-text');
        var okBtn = document.getElementById('confirm-dialog-ok');
        var cancelBtn = document.getElementById('confirm-dialog-cancel');
        var pending = null;

        var ICON_BASE = 'w-11 h-11 shrink-0 rounded-full flex items-center justify-center text-xl ';
        var OK_BASE = 'rounded-lg px-5 py-2.5 text-sm font-semibold text-white ';
        var TONES = {
            danger: {
                icon: ICON_BASE + 'bg-red-50 text-red-600',
                ok: OK_BASE + 'bg-red-600 hover:bg-red-700'
            },
            primary: {
                icon: ICON_BASE + 'bg-teal-50 text-teal-700',
                ok: OK_BASE + 'bg-teal-700 hover:bg-teal-800'
            }
        };

        // Turn the plain message into title, text, button label, tone, and icon
        function describe(form) {
            var d = form.dataset;
            var msg = d.confirmMessage || '';
            var idx = msg.indexOf('?');
            var title = idx > -1 ? msg.slice(0, idx + 1) : msg;
            var text = idx > -1 ? msg.slice(idx + 1).trim() : '';
            var lower = msg.toLowerCase();

            var tone = 'primary';
            var label = 'Yes, continue';
            var icon = 'ti ti-help';

            if (lower.indexOf('deactivate') === 0) {
                tone = 'danger';
                label = 'Yes, deactivate';
                icon = 'ti ti-user-off';
            } else if (lower.indexOf('activate') === 0) {
                tone = 'primary';
                label = 'Yes, activate';
                icon = 'ti ti-user-check';
            } else if (lower.indexOf('delete') !== -1) {
                tone = 'danger';
                label = 'Yes, delete';
                icon = 'ti ti-trash';
            }

            return {
                title: d.confirmTitle || title || 'Are you sure?',
                text: d.confirmText || text,
                label: d.confirmButton || label,
                tone: TONES[d.confirmTone] ? d.confirmTone : tone,
                icon: d.confirmIcon || icon
            };
        }

        function openDialog(form) {
            var info = describe(form);
            pending = form;
            titleEl.textContent = info.title;
            textEl.textContent = info.text;
            textEl.hidden = info.text === '';
            okBtn.textContent = info.label;
            okBtn.className = TONES[info.tone].ok;
            iconWrap.className = TONES[info.tone].icon;
            iconWrap.innerHTML = '<i class="' + info.icon + '"></i>';
            dialog.showModal();
        }

        // Find old confirm('...') handlers and move the message onto the form
        function upgrade() {
            var re = /confirm\(\s*(['"])((?:\\.|(?!\1)[^\\])*)\1\s*\)/;
            document.querySelectorAll('[onsubmit*="confirm("], [onclick*="confirm("]').forEach(function(el) {
                var isForm = el.tagName === 'FORM';
                var attr = isForm ? 'onsubmit' : 'onclick';
                var m = (el.getAttribute(attr) || '').match(re);
                if (!m) return;
                var form = isForm ? el : el.closest('form');
                if (!form) return;
                form.dataset.confirmMessage = m[2].replace(/\\(['"])/g, '$1');
                el.removeAttribute(attr);
            });
        }

        document.addEventListener('submit', function(e) {
            var form = e.target;
            if (!form || !form.dataset || !form.dataset.confirmMessage) return;
            e.preventDefault();
            openDialog(form);
        }, true);

        okBtn.addEventListener('click', function() {
            var form = pending;
            pending = null;
            dialog.close();
            if (form) form.submit();
        });

        cancelBtn.addEventListener('click', function() {
            pending = null;
            dialog.close();
        });

        // Clicking the dark area outside the box also closes the dialog (Esc works by default)
        dialog.addEventListener('click', function(e) {
            if (e.target === dialog) {
                pending = null;
                dialog.close();
            }
        });

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', upgrade);
        } else {
            upgrade();
        }
    })();
</script>
