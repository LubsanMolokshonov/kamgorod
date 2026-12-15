/**
 * Publication Form Handler
 */

document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('publicationForm');
    if (!form) return;

    const typeField = form.querySelector('#publication_type');
    const noticeBlock = form.querySelector('#articleNoticeBlock');
    function syncArticleNotice() {
        if (!typeField || !noticeBlock) return;
        const selected = typeField.options[typeField.selectedIndex];
        noticeBlock.hidden = !selected || selected.dataset.article !== '1';
        const agreement = form.querySelector('#agreement');
        const notice = noticeBlock.querySelector('#editionNotice');
        if (!agreement || !notice) return;
        const version = noticeBlock.hidden ? 'on' : notice.dataset.version;
        // Переход на статью меняет условия уже отмеченной формы.
        if (agreement.value !== version) agreement.checked = false;
        agreement.value = version;
        if (noticeBlock.hidden) agreement.removeAttribute('aria-describedby');
        else agreement.setAttribute('aria-describedby', notice.id);
    }
    if (typeField) typeField.addEventListener('change', syncArticleNotice);
    window.addEventListener('pageshow', syncArticleNotice);
    syncArticleNotice();

    // Character counter for annotation
    const annotation = document.getElementById('annotation');
    const annotationCount = document.getElementById('annotationCount');

    if (annotation && annotationCount) {
        annotation.addEventListener('input', function() {
            annotationCount.textContent = this.value.length;
        });
    }

    // Маска телефона: формат +7 (XXX) XXX-XX-XX (та же логика, что на вебинарах).
    const phoneInput = document.getElementById('phone');
    if (phoneInput) {
        phoneInput.addEventListener('input', function(e) {
            let value = e.target.value.replace(/\D/g, '');
            if (value.startsWith('8')) {
                value = '7' + value.substring(1);
            }
            if (value.length > 11) {
                value = value.substring(0, 11);
            }
            let formatted = '+7';
            if (value.length > 1) { formatted += ' (' + value.substring(1, 4); }
            if (value.length >= 4) { formatted += ') ' + value.substring(4, 7); }
            if (value.length >= 7) { formatted += '-' + value.substring(7, 9); }
            if (value.length >= 9) { formatted += '-' + value.substring(9, 11); }
            e.target.value = formatted;
        });
        phoneInput.addEventListener('focus', function(e) {
            if (!e.target.value || e.target.value === '+7') {
                e.target.value = '+7 ';
            }
        });
    }

    // File upload area
    const fileUploadArea = document.getElementById('fileUploadArea');
    const fileInput = document.getElementById('publication_file');
    const fileUploadContent = fileUploadArea.querySelector('.file-upload-content');
    const filePreview = fileUploadArea.querySelector('.file-preview');

    if (fileInput && fileUploadArea) {
        // Drag and drop
        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
            fileUploadArea.addEventListener(eventName, preventDefaults, false);
        });

        function preventDefaults(e) {
            e.preventDefault();
            e.stopPropagation();
        }

        ['dragenter', 'dragover'].forEach(eventName => {
            fileUploadArea.addEventListener(eventName, () => {
                fileUploadArea.classList.add('dragover');
            });
        });

        ['dragleave', 'drop'].forEach(eventName => {
            fileUploadArea.addEventListener(eventName, () => {
                fileUploadArea.classList.remove('dragover');
            });
        });

        fileUploadArea.addEventListener('drop', function(e) {
            const files = e.dataTransfer.files;
            if (files.length) {
                fileInput.files = files;
                handleFile(files[0]);
            }
        });

        fileInput.addEventListener('change', function() {
            if (this.files.length) {
                handleFile(this.files[0]);
            }
        });
        fileInput.addEventListener('invalid', () => {
            if (!fileInput.classList.contains('error')) {
                showError(fileInput, 'Прикрепите файл публикации');
            }
        });

        function handleFile(file) {
            // Validate file type
            const allowedTypes = ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
            if (!allowedTypes.includes(file.type)) {
                resetFile();
                showError(fileInput, 'Разрешены только файлы PDF, DOC, DOCX');
                return;
            }

            // Validate size (10MB)
            if (file.size > 10 * 1024 * 1024) {
                resetFile();
                showError(fileInput, 'Максимальный размер файла — 10 МБ');
                return;
            }

            // Show preview
            fileUploadContent.style.display = 'none';
            filePreview.style.display = 'flex';
            filePreview.querySelector('.file-name').textContent = file.name;
            filePreview.querySelector('.file-size').textContent = formatFileSize(file.size);

            clearError(fileInput);

            // Trigger AI analysis of the file
            analyzeFile(file);
        }

        // Remove file
        const removeBtn = filePreview.querySelector('.file-remove');
        if (removeBtn) {
            removeBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                resetFile();
                fileInput.focus();
            });
        }

        function resetFile() {
            analysisAbortController?.abort();
            fileInput.value = '';
            fileUploadContent.style.display = 'block';
            filePreview.style.display = 'none';
            document.getElementById('analysisIndicator')?.remove();
            clearError(fileInput);
        }
    }

    // Format file size
    function formatFileSize(bytes) {
        if (bytes < 1024) return bytes + ' Б';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' КБ';
        return (bytes / (1024 * 1024)).toFixed(1) + ' МБ';
    }

    // FAQ toggle
    document.querySelectorAll('.faq-question').forEach(button => {
        button.addEventListener('click', function() {
            const item = this.closest('.faq-item');
            item.classList.toggle('active');
        });
    });

    // Sidebar collapsible sections
    document.querySelectorAll('.sidebar-section.collapsible .sidebar-title').forEach(title => {
        title.addEventListener('click', function() {
            const section = this.closest('.sidebar-section');
            section.classList.toggle('expanded');
            const icon = this.querySelector('.toggle-icon');
            if (icon) {
                icon.textContent = section.classList.contains('expanded') ? '−' : '+';
            }
        });
    });

    // AI File Analysis
    var analysisAbortController = null;

    async function analyzeFile(file) {
        // Remove previous indicator if any
        var prevIndicator = document.getElementById('analysisIndicator');
        if (prevIndicator) prevIndicator.remove();

        // Abort previous analysis if still running
        if (analysisAbortController) {
            analysisAbortController.abort();
        }
        const controller = new AbortController();
        analysisAbortController = controller;

        // Show loading indicator
        var container = document.getElementById('analysisIndicatorContainer');
        if (!container) return;

        var indicator = document.createElement('div');
        indicator.id = 'analysisIndicator';
        indicator.className = 'analysis-loading';
        indicator.innerHTML = '<span class="spinner-small"></span> Анализируем содержание файла...';
        container.appendChild(indicator);

        try {
            var formData = new FormData();
            formData.append('publication_file', file);
            formData.append('csrf_token', document.querySelector('input[name="csrf_token"]').value);

            var response = await fetch('/ajax/analyze-publication.php', {
                method: 'POST',
                body: formData,
                signal: controller.signal
            });

            var result = await response.json();
            if (controller.signal.aborted) return;

            if (result.success && result.suggestions) {
                fillFormWithSuggestions(result.suggestions);
                indicator.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg> Поля заполнены автоматически. Вы можете их отредактировать.';
                indicator.className = 'analysis-success';

                // Auto-remove success message after 8 seconds
                setTimeout(() => indicator.remove(), 8000);
            } else {
                // Analysis failed — silently remove indicator, user fills manually
                indicator.remove();
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                console.error('Analysis error:', error);
            }
            indicator.remove();
        } finally {
            if (analysisAbortController === controller) analysisAbortController = null;
        }
    }

    // Поле, заполненное подсказкой ИИ, при первом фокусе выделяем целиком — чтобы
    // правка ЗАМЕНЯЛА текст, а не вставлялась в середину. Иначе при ручной правке
    // ИИ-варианта названия две строки слипаются («...англ«официальное название»ийского
    // языка») — именно так появлялись битые заголовки публикаций.
    function enableReplaceOnFirstFocus(field) {
        if (!field || field.dataset.aiReplaceBound === '1') return;
        field.dataset.aiReplaceBound = '1';
        field.dataset.aiFilled = '1';
        field.classList.add('ai-filled');
        field.addEventListener('focus', function() {
            if (field.dataset.aiFilled === '1') {
                // setTimeout(0) — чтобы select() сработал ПОСЛЕ установки каретки кликом
                setTimeout(function() {
                    if (field.dataset.aiFilled === '1') { try { field.select(); } catch (e) {} }
                }, 0);
            }
        });
        field.addEventListener('input', function() {
            field.dataset.aiFilled = '';
            field.classList.remove('ai-filled');
        }, { once: true });
    }

    function fillFormWithSuggestions(suggestions) {
        // Title — fill only if empty
        var titleField = document.getElementById('title');
        if (titleField && !titleField.value.trim() && suggestions.title) {
            titleField.value = suggestions.title;
            clearError(titleField);
            enableReplaceOnFirstFocus(titleField);
        }

        // Annotation — fill only if empty
        var annotationField = document.getElementById('annotation');
        if (annotationField && !annotationField.value.trim() && suggestions.annotation) {
            annotationField.value = suggestions.annotation;
            clearError(annotationField);
            // Update character counter
            if (annotationCount) {
                annotationCount.textContent = suggestions.annotation.length;
            }
        }

        // Publication type — fill only if not selected
        var typeSelect = document.getElementById('publication_type');
        if (typeSelect && !typeSelect.value && suggestions.publication_type_id) {
            typeSelect.value = suggestions.publication_type_id;
            syncArticleNotice();
            clearError(typeSelect);
        }

        // Direction checkboxes — fill only if none are checked
        if (suggestions.direction_ids && suggestions.direction_ids.length > 0) {
            var directionCheckboxes = document.querySelectorAll('#directionsSelector input[type="checkbox"]');
            var anyDirectionChecked = Array.from(directionCheckboxes).some(function(cb) { return cb.checked; });
            if (!anyDirectionChecked) {
                suggestions.direction_ids.forEach(function(id) {
                    var cb = document.querySelector('#directionsSelector input[value="' + id + '"]');
                    if (cb) cb.checked = true;
                });
                // Clear direction error if any
                var dirSelector = document.getElementById('directionsSelector');
                if (dirSelector) {
                    var errorEl = dirSelector.parentElement.querySelector('.error-message');
                    if (errorEl) {
                        errorEl.textContent = '';
                        errorEl.style.display = 'none';
                    }
                }
            }
        }

        // Subject checkboxes — fill only if none are checked
        if (suggestions.subject_ids && suggestions.subject_ids.length > 0) {
            var subjectCheckboxes = document.querySelectorAll('#subjectsSelector input[type="checkbox"]');
            var anySubjectChecked = Array.from(subjectCheckboxes).some(function(cb) { return cb.checked; });
            if (!anySubjectChecked) {
                suggestions.subject_ids.forEach(function(id) {
                    var cb = document.querySelector('#subjectsSelector input[value="' + id + '"]');
                    if (cb) cb.checked = true;
                });
            }
        }
    }

    let submitting = false;
    const submitError = document.getElementById('publicationSubmitError');
    form.addEventListener('submit', async function(e) {
        e.preventDefault();

        if (submitting || !validateForm()) return;

        const submitBtn = document.getElementById('submitBtn');
        const btnText = submitBtn.querySelector('.btn-text');
        const btnLoader = submitBtn.querySelector('.btn-loader');

        submitting = true;
        submitError.textContent = '';
        btnText.style.display = 'none';
        btnLoader.style.display = 'inline-flex';
        submitBtn.disabled = true;

        try {
            const formData = new FormData(form);

            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: formData
            });

            const result = await response.json();

            if (result.success && result.redirect_url) {
                window.location.assign(result.redirect_url);
                return;
            }

            if (result.field === 'publication_file') {
                showError(fileInput, result.message);
                fileInput.focus();
            } else {
                submitError.textContent = result.message || 'Не удалось отправить материал. Попробуйте ещё раз.';
            }
        } catch (error) {
            console.error('Error:', error);
            submitError.textContent = 'Не удалось отправить материал. Попробуйте ещё раз.';
        }
        btnText.style.display = 'inline';
        btnLoader.style.display = 'none';
        submitBtn.disabled = false;
        submitting = false;
    });

    // Validation
    function validateForm() {
        let isValid = true;

        // Required fields
        const required = ['email', 'author_name', 'organization', 'title', 'annotation', 'publication_type'];
        required.forEach(fieldId => {
            const field = document.getElementById(fieldId);
            if (field && !field.value.trim()) {
                showError(field, 'Это поле обязательно');
                isValid = false;
            } else if (field) {
                clearError(field);
            }
        });

        // Email validation
        const email = document.getElementById('email');
        if (email && email.value) {
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (!emailRegex.test(email.value)) {
                showError(email, 'Введите корректный email');
                isValid = false;
            }
        }

        // At least one direction tag
        const checkedDirections = document.querySelectorAll('#directionsSelector input:checked');
        if (checkedDirections.length === 0) {
            const selector = document.getElementById('directionsSelector');
            if (selector) {
                const errorEl = selector.parentElement.querySelector('.error-message');
                if (errorEl) {
                    errorEl.textContent = 'Выберите хотя бы одно направление';
                    errorEl.style.display = 'block';
                }
            }
            isValid = false;
        }

        // File
        const fileInput = document.getElementById('publication_file');
        if (fileInput && !fileInput.files.length) {
            showError(fileInput, 'Прикрепите файл публикации');
            isValid = false;
        }

        // Agreement
        const agreement = document.getElementById('agreement');
        if (agreement && !agreement.checked) {
            alert('Необходимо подтвердить авторство материала');
            isValid = false;
        }

        return isValid;
    }

    function showError(field, message) {
        const errorEl = (field.closest('.rd-form-group') || field.closest('.form-group'))?.querySelector('.error-message');
        if (errorEl) {
            errorEl.textContent = message;
            errorEl.style.display = 'block';
        }
        field.classList.add('error');
        field.setAttribute('aria-invalid', 'true');
    }

    function clearError(field) {
        const errorEl = (field.closest('.rd-form-group') || field.closest('.form-group'))?.querySelector('.error-message');
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.style.display = 'none';
        }
        field.classList.remove('error');
        field.removeAttribute('aria-invalid');
    }

    // Clear errors on input
    form.querySelectorAll('input, textarea, select').forEach(field => {
        if (field === fileInput) return;
        field.addEventListener('input', () => clearError(field));
        field.addEventListener('change', () => clearError(field));
    });
});
