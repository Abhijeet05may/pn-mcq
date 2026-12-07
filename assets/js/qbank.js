(function() {
    'use strict';

    window.qbank = window.qbank || {};

    // --- Type Switching ---
    
    function switchType() {
        const typeEl = document.querySelector('input[name="question_type"]:checked');
        if (!typeEl) return;
        const type = typeEl.value;

        const optionsArea = document.getElementById('options-area');
        const numericalArea = document.getElementById('numerical-area');
        const passageWrap = document.getElementById('passage-select-wrap');
        const correctTicks = document.querySelectorAll('.correct-tick');

        // Toggle areas
        if (type === 'numerical') {
            if (optionsArea) optionsArea.style.display = 'none';
            if (numericalArea) numericalArea.style.display = 'block';
            if (passageWrap) passageWrap.style.display = 'none';
        } else if (type === 'passage') {
            if (optionsArea) optionsArea.style.display = 'block';
            if (numericalArea) numericalArea.style.display = 'none';
            if (passageWrap) passageWrap.style.display = 'block';
        } else {
            // single or multiple
            if (optionsArea) optionsArea.style.display = 'block';
            if (numericalArea) numericalArea.style.display = 'none';
            if (passageWrap) passageWrap.style.display = 'none';
        }

        // Toggle radio vs checkbox behavior
        const isMultiple = (type === 'multiple');
        correctTicks.forEach(tick => {
            // If switching from multiple to single, keep only the first checked
            if (!isMultiple && typeEl.dataset.prevType === 'multiple') {
                const firstChecked = document.querySelector('.correct-tick:checked');
                if (firstChecked && tick !== firstChecked) {
                    tick.checked = false;
                }
            }
        });

        typeEl.dataset.prevType = type;
    }

    function enforceSingleTick(checkbox) {
        const typeEl = document.querySelector('input[name="question_type"]:checked');
        if (typeEl && (typeEl.value === 'single' || typeEl.value === 'passage')) {
            if (checkbox.checked) {
                document.querySelectorAll('.correct-tick').forEach(t => {
                    if (t !== checkbox) t.checked = false;
                });
            }
        }
    }

    // --- Options in Figure ---

    function toggleFigureOptions() {
        const cb = document.getElementById('f-options-in-figure');
        if (!cb) return;
        const inFigure = cb.checked;
        
        for (let i = 1; i <= 4; i++) {
            const textarea = document.getElementById('f-opt' + i);
            const preview = document.getElementById('preview-opt' + i);
            if (textarea) {
                if (inFigure) {
                    textarea.value = '';
                    textarea.disabled = true;
                    if (preview) preview.innerHTML = '<em style="color: var(--text-faint);">Choices are in the figure</em>';
                } else {
                    textarea.disabled = false;
                    renderPreview(textarea, preview);
                }
            }
        }
    }

    // --- Add Option ---

    function addOption() {
        for (let i = 5; i <= 6; i++) {
            const row = document.getElementById('option-row-' + i);
            if (row && row.style.display === 'none') {
                row.style.display = 'flex';
                // Focus the newly added textarea
                const ta = document.getElementById('f-opt' + i);
                if (ta) ta.focus();
                
                // Hide button if we reached 6; else it names the next letter.
                const btnWrap = document.getElementById('add-option-wrap');
                if (i === 6) {
                    if (btnWrap) btnWrap.style.display = 'none';
                } else if (btnWrap && btnWrap.querySelector('button')) {
                    btnWrap.querySelector('button').textContent = '+ Add option ' + String.fromCharCode(97 + i);
                }
                break;
            }
        }
    }

    // --- KaTeX Preview ---

    let debounceTimer;
    
    function renderPreview(textarea, previewDiv) {
        if (!textarea || !previewDiv || textarea.disabled) return;
        
        let text = textarea.value;
        if (!text.trim()) {
            previewDiv.innerHTML = '';
            return;
        }

        // Replace newlines with <br> for plain text rendering before KaTeX
        // But only outside of math blocks. An easy approximation is just setting innerText and then rendering,
        // but innerText might lose HTML tags. We will set textContent, replace \n with <br>, then renderMathInElement.
        
        // The same renderer as the student's screen, so pictures and tables
        // show in the order they are stored (assets/js/rich-text.js).
        if (window.RichText) {
            previewDiv.innerHTML = window.RichText.html(text, { staff: true });
            window.RichText.bind(previewDiv);
        } else {
            const escaped = document.createElement('div');
            escaped.textContent = text;
            previewDiv.innerHTML = escaped.innerHTML.replace(/\n/g, '<br>');
        }
        if (window.RichEditor) {
            window.RichEditor.decorate(textarea, previewDiv);
        }

        try {
            if (window.renderMathInElement) {
                renderMathInElement(previewDiv, {
                    delimiters: [
                        {left: '$$', right: '$$', display: true},
                        {left: '\\[', right: '\\]', display: true},
                        {left: '$', right: '$', display: false},
                        {left: '\\(', right: '\\)', display: false}
                    ],
                    throwOnError: false,
                    errorColor: getComputedStyle(document.documentElement)
                        .getPropertyValue('--state-danger').trim() || undefined,
                    errorCallback: function(msg, err) {
                        const errSpan = document.createElement('span');
                        errSpan.className = 'katex-error';
                        errSpan.textContent = msg;
                        previewDiv.appendChild(errSpan);
                    }
                });
            }
            if (window.RichText && window.RichText.markLatex) {
                window.RichText.markLatex(previewDiv);
            }
        } catch (e) {
            previewDiv.innerHTML += '<span class="katex-error">' + e.message + '</span>';
        }
    }

    function initKaTeX() {
        const editors = document.querySelectorAll('.katex-editor');
        editors.forEach(textarea => {
            const previewId = textarea.id.replace('f-', 'preview-');
            const previewDiv = document.getElementById(previewId) || textarea.nextElementSibling;
            
            if (previewDiv && previewDiv.classList.contains('katex-preview')) {
                // Initial render
                renderPreview(textarea, previewDiv);
                
                // Bind input
                textarea.addEventListener('input', function() {
                    clearTimeout(debounceTimer);
                    debounceTimer = setTimeout(() => renderPreview(textarea, previewDiv), 250);
                });
            }
        });
    }

    // --- Image Preview ---

    function initImagePreviews() {
        document.querySelectorAll('.image-upload').forEach(input => {
            input.addEventListener('change', function() {
                const previewId = this.dataset.preview;
                const previewWrap = document.getElementById(previewId);
                if (!previewWrap) return;

                if (this.files && this.files[0]) {
                    const reader = new FileReader();
                    reader.onload = function(e) {
                        previewWrap.innerHTML = '<img src="' + e.target.result + '" style="max-width: 100%; max-height: 100%;">';
                    };
                    reader.readAsDataURL(this.files[0]);
                } else {
                    previewWrap.innerHTML = '<span style="color: var(--text-faint); font-size: 12px;">No image</span>';
                }
            });
        });
    }

    // --- Initialization ---

    document.addEventListener('DOMContentLoaded', function() {
        initKaTeX();
        switchType();
        toggleFigureOptions();
        initImagePreviews();
    });

    // Expose functions globally for inline onclick/onchange attributes
    window.qbank.switchType = switchType;
    window.qbank.enforceSingleTick = enforceSingleTick;
    window.qbank.toggleFigureOptions = toggleFigureOptions;
    window.qbank.addOption = addOption;

})();
