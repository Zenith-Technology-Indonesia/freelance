$(function () {
    const $pageData = $('#announcementPageData');

    if ($pageData.length) {
        const pageData = JSON.parse($pageData.text());
        const records = pageData.records;
        const labels = pageData.labels;
        const $formModal = $('#announcementFormModal');
        const $detailModal = $('#announcementDetailModal');
        const $publishModal = $('#announcementPublishModal');
        const formModal = bootstrap.Modal.getOrCreateInstance($formModal[0]);
        const detailModal = bootstrap.Modal.getOrCreateInstance($detailModal[0]);
        const publishModal = bootstrap.Modal.getOrCreateInstance($publishModal[0]);
        const csrf = $('meta[name="csrf-token"]').attr('content');
        const escapeHtml = value => $('<div>').text(value || '').html();
        let selectedFiles = [];
        let existingFiles = [];
        let pendingAnnouncement = null;
        const $announcementRows = $('[data-announcement-row]');
        const rowsPerPage = 10;
        let filteredRows = $announcementRows;
        let currentPage = 1;

        function showDetail(item) {
            const files = item.files || [];
            const isPublished = Boolean(item.published_at);
            const fileLinks = files.length
                ? files.map(file =>
                    `<div class="announcement-attachment-row">` +
                        `<a class="announcement-attachment" href="${escapeHtml(file.url)}" target="_blank" rel="noopener">` +
                            `<span class="material-symbols-outlined" aria-hidden="true">description</span>` +
                            `<span class="announcement-attachment-name">${escapeHtml(file.name)}</span>` +
                            `<span class="material-symbols-outlined ms-auto" aria-hidden="true">open_in_new</span>` +
                        `</a>` +
                        `<a class="announcement-download-link" href="${escapeHtml(file.url)}" download="${escapeHtml(file.name)}" title="${labels.download}" aria-label="${labels.download}: ${escapeHtml(file.name)}">` +
                            `<span class="material-symbols-outlined" aria-hidden="true">download</span>` +
                        `</a>` +
                    `</div>`
                ).join('')
                : `<span class="text-muted">${labels.noFiles}</span>`;
            const dateValue = item.published_at || item.created_at;
            const date = dateValue ? new Date(dateValue) : null;
            const locale = $('html').attr('lang') === 'id' ? 'id-ID' : 'en-US';
            const formattedDate = date && !Number.isNaN(date.getTime())
                ? new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeStyle: 'short' }).format(date)
                : '';

            $('#announcementDetail').html(
                `<div class="announcement-detail">` +
                    `<div class="announcement-detail-header">` +
                        `<div><span class="announcement-detail-kicker">${labels.detail}</span>` +
                        `<h3 class="announcement-detail-title">${escapeHtml(item.title)}</h3></div>` +
                        `<span class="announcement-status-badge ${isPublished ? 'is-published' : 'is-draft'}">` +
                            `<span class="material-symbols-outlined" aria-hidden="true">${isPublished ? 'campaign' : 'edit_note'}</span>` +
                            `${isPublished ? labels.published : labels.draft}</span>` +
                    `</div>` +
                    `${formattedDate ? `<div class="announcement-detail-meta"><span class="material-symbols-outlined" aria-hidden="true">calendar_today</span>${isPublished ? labels.publishedOn : labels.createdOn}: ${formattedDate}</div>` : ''}` +
                    `<section class="announcement-detail-section"><h6>${labels.description}</h6>` +
                        `<div class="announcement-detail-description">${escapeHtml(item.description)}</div></section>` +
                    `<section class="announcement-detail-section"><h6>${labels.attachments}</h6>` +
                        `<div class="announcement-attachment-list">${fileLinks}</div></section>` +
                `</div>`
            );
            detailModal.show();
        }

        function renderSelectedFiles() {
            const $preview = $('#selectedFilesPreview').empty();

            if (!existingFiles.length && !selectedFiles.length) {
                $preview.append($('<div>', { class: 'text-muted' }).text(labels.noFilesSelected));
                return;
            }

            existingFiles.forEach(file => {
                const $row = $('<div>', { class: 'announcement-existing-file' });
                const $info = $('<div>', { class: 'd-flex align-items-center gap-3' });
                const $name = $('<span>', { class: 'announcement-existing-file-name' }).text(file.name);
                const $removeLabel = $('<label>');
                const $removeCheckbox = $('<input>', {
                    type: 'checkbox',
                    class: 'form-check-input mt-0',
                    name: 'remove_files[]',
                    value: file.id
                });

                $info.append($('<span>', {
                    class: 'material-symbols-outlined',
                    'aria-hidden': 'true'
                }).text('insert_drive_file'), $name);
                $removeLabel.append($removeCheckbox, $('<span>').text(labels.removeFile));
                $row.append($info, $removeLabel);
                $preview.append($row);
            });

            selectedFiles.forEach((file, index) => {
                const $file = $('<div>', { class: 'announcement-selected-file' });
                const $info = $('<div>', { class: 'd-flex align-items-center gap-3' });
                const $name = $('<span>', { class: 'announcement-selected-file-name' }).text(file.name);
                const $remove = $('<button>', {
                    type: 'button',
                    class: 'announcement-selected-file-remove',
                    title: labels.removeSelectedFile,
                    'aria-label': labels.removeSelectedFile,
                    'data-file-index': index
                }).append($('<span>', {
                    class: 'material-symbols-outlined',
                    'aria-hidden': 'true'
                }).text('close'));

                $info.append($('<span>', {
                    class: 'material-symbols-outlined',
                    'aria-hidden': 'true'
                }).text('insert_drive_file'), $name);
                $file.append($info, $remove);
                $preview.append($file);
            });
        }

        function rowItem($row) {
            return records[$row.data('id')];
        }

        function paginationButton(label, page, disabled, active) {
            return `<button type="button" class="document-page-btn${active ? ' active' : ''}" data-page="${page}"${disabled ? ' disabled' : ''}${active ? ' aria-current="page"' : ''}>${label}</button>`;
        }

        function buildPageNumbers(current, last) {
            if (last <= 7) {
                return Array.from({ length: last }, (_, index) => index + 1);
            }

            const pages = [1];
            if (current > 3) pages.push('…');

            for (let page = Math.max(2, current - 1); page <= Math.min(last - 1, current + 1); page++) {
                pages.push(page);
            }

            if (current < last - 2) pages.push('…');
            pages.push(last);
            return pages;
        }

        function renderPagination() {
            const total = filteredRows.length;
            const lastPage = Math.max(Math.ceil(total / rowsPerPage), 1);
            currentPage = Math.min(currentPage, lastPage);

            $announcementRows.hide();
            filteredRows.slice((currentPage - 1) * rowsPerPage, currentPage * rowsPerPage).show();

            $('#announcementNoResults').toggleClass('d-none', total > 0);
            $('#announcementPaginationWrap').toggleClass('d-none', total === 0);
            if (!total) {
                $('#announcementPaginationInfo, #announcementPagination').empty();
                return;
            }

            const from = (currentPage - 1) * rowsPerPage + 1;
            const to = Math.min(currentPage * rowsPerPage, total);
            $('#announcementPaginationInfo').text(`${labels.showing} ${from}-${to} ${labels.of} ${total}`);

            const buttons = [
                paginationButton(labels.previous, Math.max(currentPage - 1, 1), currentPage <= 1, false),
                ...buildPageNumbers(currentPage, lastPage).map(page => page === '…'
                    ? '<span class="document-page-ellipsis" aria-hidden="true">…</span>'
                    : paginationButton(page, page, false, page === currentPage)),
                paginationButton(labels.next, Math.min(currentPage + 1, lastPage), currentPage >= lastPage, false),
            ];
            $('#announcementPagination').html(buttons.join(''));
        }

        $('.announcement-row').on('click', function () {
            showDetail(rowItem($(this)));
        });

        $('#searchAnnouncement').on('input', function () {
            const keyword = String($(this).val() || '').trim().toLocaleLowerCase();
            filteredRows = $announcementRows.filter(function () {
                return $(this).children('td').slice(0, 5).text().toLocaleLowerCase().includes(keyword);
            });
            currentPage = 1;
            renderPagination();
        });

        $('#announcementPagination').on('click', 'button[data-page]', function () {
            currentPage = Number($(this).attr('data-page'));
            renderPagination();
        });

        renderPagination();

        $('.announcement-actions button').on('click', function (event) {
            event.stopPropagation();

            const $row = $(this).closest('tr');
            const item = rowItem($row);
            if (!item) return;

            if ($(this).hasClass('action-detail')) {
                showDetail(item);
            }

            if ($(this).hasClass('action-edit')) {
                $('#announcementForm')[0].reset();
                $('.form-error').text('');
                selectedFiles = [];
                existingFiles = item.files || [];
                renderSelectedFiles();
                $('#announcementId').val(item.id);
                $('[name="title"]').val(item.title);
                $('[name="description"]').val(item.description);
                $formModal.find('.modal-title').text(labels.edit);
                formModal.show();
            }

            if ($(this).hasClass('action-delete') && confirm(labels.deleteConfirmation)) {
                $.ajax({
                    url: `/announcements/${item.id}`,
                    method: 'DELETE',
                    headers: { 'X-CSRF-TOKEN': csrf }
                }).done(() => location.reload())
                    .fail(xhr => alert(xhr.responseJSON?.message || labels.deleteFailed));
            }

            if ($(this).hasClass('action-publish')) {
                pendingAnnouncement = item;
                $('#announcementPublishTarget').text(item.title);
                $('#announcementPublishError').addClass('d-none').text('');
                $('#confirmAnnouncementPublish').prop('disabled', false);
                publishModal.show();
            }
        });

        $('#announcementFiles').on('change', function () {
            selectedFiles = selectedFiles.concat(Array.from(this.files));
            this.value = '';
            renderSelectedFiles();
        });

        $('#selectedFilesPreview').on('click', '.announcement-selected-file-remove', function () {
            const removeIndex = Number($(this).attr('data-file-index'));
            selectedFiles = selectedFiles.filter((file, index) => index !== removeIndex);
            renderSelectedFiles();
        });

        $('#createAnnouncement').on('click', function () {
            $('#announcementForm')[0].reset();
            $('#announcementId').val('');
            $('.form-error').text('');
            selectedFiles = [];
            existingFiles = [];
            renderSelectedFiles();
            $formModal.find('.modal-title').text(labels.create);
            formModal.show();
        });

        $('#confirmAnnouncementPublish').on('click', function () {
            if (!pendingAnnouncement) return;

            const $button = $(this).prop('disabled', true);
            $.ajax({
                url: `/announcements/${pendingAnnouncement.id}/publish`,
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf }
            }).done(() => location.reload())
                .fail(xhr => {
                    $('#announcementPublishError')
                        .removeClass('d-none')
                        .text(xhr.responseJSON?.message || labels.publishFailed);
                    $button.prop('disabled', false);
                });
        });

        $publishModal.on('hidden.bs.modal', function () {
            pendingAnnouncement = null;
            $('#announcementPublishError').addClass('d-none').text('');
            $('#confirmAnnouncementPublish').prop('disabled', false);
        });

        $('#announcementForm').on('submit', function (event) {
            event.preventDefault();

            const id = $('#announcementId').val();
            const data = new FormData(this);
            const url = id ? `/announcements/${id}` : '/announcements';
            if (id) data.append('_method', 'PUT');
            selectedFiles.forEach(file => data.append('files[]', file, file.name));

            $.ajax({
                url,
                method: 'POST',
                data,
                processData: false,
                contentType: false,
                headers: { 'X-CSRF-TOKEN': csrf }
            }).done(() => location.reload())
                .fail(xhr => $('.form-error').text(xhr.responseJSON?.message || labels.saveFailed));
        });

        const openId = new URLSearchParams(window.location.search).get('open');
        if (openId && records[openId]) showDetail(records[openId]);
    }

    const $employeeModal = $('#employeeAnnouncementModal');
    if ($employeeModal.length) {
        $employeeModal.on('click', '[data-announcement-return]', function (event) {
            if (window.history.length > 1) {
                event.preventDefault();
                window.history.back();
            }
        });
        bootstrap.Modal.getOrCreateInstance($employeeModal[0]).show();
    }
});
