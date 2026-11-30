document.addEventListener('DOMContentLoaded', function () {
    const config = window.attendanceListConfig || {};
    const appUrl = document.querySelector('meta[name="app-url"]')?.content || '';
    const tableBody = document.getElementById('attendanceListTableBody');
    const dateInput = document.getElementById('attendanceListDate');
    const searchInput = document.getElementById('attendanceListSearch');
    const exportButton = document.getElementById('attendanceListExport');
    const paginationWrap = document.getElementById('attendanceListPaginationWrap');
    const paginationInfo = document.getElementById('attendanceListPaginationInfo');
    const pagination = document.getElementById('attendanceListPagination');
    const modalElement = document.getElementById('photographicEvidenceModal');
    const evidenceModal = bootstrap.Modal.getOrCreateInstance(modalElement);
    const evidenceForm = document.getElementById('photographicEvidenceForm');
    const evidenceFile = document.getElementById('photographicEvidenceFile');
    const evidencePreview = document.getElementById('photographicEvidencePreview');
    const evidencePlaceholder = document.getElementById('photographicEvidencePlaceholder');
    const evidenceError = document.getElementById('photographicEvidenceError');
    const evidenceSubmit = document.getElementById('photographicEvidenceSubmit');
    let activeEvidence = null;
    let currentPage = 1;
    let searchTimer = null;

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[character];
        });
    }

    function formatTime(value) {
        if (!value || String(value).startsWith('00:00:00')) {
            return '-';
        }
        return escapeHtml(String(value).slice(0, 5));
    }

    function photoCell(url, label) {
        if (!url) {
            return '<span class="attendance-photo-empty">-</span>';
        }

        const safeUrl = escapeHtml(url);
        return `<a class="attendance-photo-link" href="${safeUrl}" target="_blank" rel="noopener noreferrer" aria-label="${escapeHtml(label)}">
            <img src="${safeUrl}" alt="${escapeHtml(label)}" loading="lazy">
        </a>`;
    }

    function evidenceCell(employee) {
        if (!employee.evidence_url) {
            return `<button type="button" class="evidence-add-button" data-employee-id="${employee.employee_id}" title="${escapeHtml(config.text?.uploadEvidence || 'Upload photo')}" aria-label="${escapeHtml(config.text?.uploadEvidence || 'Upload photo')}">
                <span class="material-symbols-outlined">edit</span>
            </button>`;
        }

        const safeUrl = escapeHtml(employee.evidence_url);
        return `<button type="button" class="evidence-thumbnail" data-employee-id="${employee.employee_id}" data-evidence-url="${safeUrl}" title="${escapeHtml(config.text?.editEvidence || 'Edit photo')}" aria-label="${escapeHtml(config.text?.editEvidence || 'Edit photo')}">
            <img src="${safeUrl}" alt="${escapeHtml(config.text?.preview || 'Photographic evidence')}" loading="lazy">
            <span class="evidence-thumbnail-overlay"><span class="material-symbols-outlined">edit</span></span>
        </button>`;
    }

    function renderRows(employees) {
        if (!employees.length) {
            tableBody.innerHTML = `<tr><td colspan="13" class="text-center text-muted py-4">${escapeHtml(config.text?.noEmployees || 'No employees found.')}</td></tr>`;
            return;
        }

        tableBody.innerHTML = employees.map(function (employee) {
            const photoUrl = escapeHtml(employee.photo_url || '');
            const status = String(employee.status || '-').toUpperCase();
            const statusClass = status === 'ACTIVE' ? 'status-ACTIVE' : '';
            const maritalStatus = employee.marital_status
                ? String(employee.marital_status).replace(/\b\w/g, character => character.toUpperCase())
                : '-';

            return `<tr>
                <td class="attendance-list-employee">
                    <div class="d-flex align-items-center gap-3">
                        <img src="${photoUrl}" alt="" class="rounded-circle" loading="lazy" onerror="this.onerror=null;this.src='${escapeHtml(appUrl)}/asset/img/avatar.png';">
                        <div class="overflow-hidden">
                            <div class="fw-semibold">${escapeHtml(employee.name || '-')}</div>
                            <div class="small text-muted">${escapeHtml(employee.email || '')}</div>
                        </div>
                    </div>
                </td>
                <td>${formatTime(employee.check_in_time)}</td>
                <td>${formatTime(employee.check_out_time)}</td>
                <td>${escapeHtml(employee.shift || '-')}</td>
                <td>${escapeHtml(employee.department || '-')}</td>
                <td>${escapeHtml(employee.partner || '-')}</td>
                <td>${photoCell(employee.check_in_photo, config.text?.checkInPhoto || 'Check-in photo')}</td>
                <td>${photoCell(employee.check_out_photo, config.text?.checkOutPhoto || 'Check-out photo')}</td>
                <td>${escapeHtml(employee.division || '-')}</td>
                <td>${escapeHtml(employee.office || '-')}</td>
                <td>${escapeHtml(maritalStatus)}</td>
                <td><span class="status-badge ${statusClass}">${escapeHtml(status)}</span></td>
                <td>${evidenceCell(employee)}</td>
            </tr>`;
        }).join('');
    }

    function pageButton(label, page, disabled) {
        return `<button type="button" class="employee-page-btn" data-page="${page}" ${disabled ? 'disabled' : ''}>${label}</button>`;
    }

    function renderPagination(data) {
        if (!data || !data.total) {
            paginationWrap.classList.add('d-none');
            paginationInfo.textContent = '';
            pagination.innerHTML = '';
            return;
        }

        paginationWrap.classList.remove('d-none');
        paginationInfo.textContent = `${data.from || 0}-${data.to || 0} / ${data.total}`;
        const current = data.current_page || 1;
        const last = data.last_page || 1;
        const pages = [];

        pages.push(pageButton('Prev', Math.max(current - 1, 1), current <= 1));
        for (let page = Math.max(1, current - 2); page <= Math.min(last, current + 2); page++) {
            pages.push(`<button type="button" class="employee-page-btn${page === current ? ' active' : ''}" data-page="${page}">${page}</button>`);
        }
        pages.push(pageButton('Next', Math.min(current + 1, last), current >= last));
        pagination.innerHTML = pages.join('');
    }

    function updateExportLink() {
        const params = new URLSearchParams({
            date: dateInput.value,
            search: searchInput.value.trim()
        });
        exportButton.href = `${config.exportUrl}?${params.toString()}`;
    }

    function loadAttendanceList(page) {
        currentPage = page || 1;
        updateExportLink();
        const params = new URLSearchParams({
            date: dateInput.value,
            search: searchInput.value.trim(),
            page: String(currentPage),
            per_page: '10'
        });

        fetch(`${config.dataUrl}?${params.toString()}`, {
            headers: { Accept: 'application/json' }
        })
            .then(async function (response) {
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.message || config.text?.loadFailed || 'Failed to load attendance data.');
                }
                return result;
            })
            .then(function (result) {
                renderRows(result.data || []);
                renderPagination(result.pagination);
            })
            .catch(function (error) {
                tableBody.innerHTML = `<tr><td colspan="13" class="text-center text-danger py-4">${escapeHtml(error.message || config.text?.loadFailed)}</td></tr>`;
                renderPagination(null);
            });
    }

    function openEvidenceModal(employeeId, evidenceUrl) {
        activeEvidence = { employeeId: employeeId, evidenceUrl: evidenceUrl || '' };
        evidenceForm.reset();
        evidenceError.classList.add('d-none');
        evidenceError.textContent = '';
        evidencePreview.classList.add('d-none');
        evidencePreview.removeAttribute('src');
        evidencePlaceholder.classList.remove('d-none');

        if (evidenceUrl) {
            evidencePreview.src = evidenceUrl;
            evidencePreview.classList.remove('d-none');
            evidencePlaceholder.classList.add('d-none');
        }
        evidenceSubmit.disabled = false;
        evidenceModal.show();
    }

    modalElement.addEventListener('hidden.bs.modal', function () {
        if (evidencePreview.dataset.objectUrl) {
            URL.revokeObjectURL(evidencePreview.dataset.objectUrl);
            delete evidencePreview.dataset.objectUrl;
        }
    });

    tableBody.addEventListener('click', function (event) {
        const button = event.target.closest('.evidence-add-button, .evidence-thumbnail');
        if (button) {
            openEvidenceModal(button.dataset.employeeId, button.dataset.evidenceUrl);
        }
    });

    evidenceFile.addEventListener('change', function () {
        const file = evidenceFile.files && evidenceFile.files[0];
        if (!file) {
            return;
        }

        if (evidencePreview.dataset.objectUrl) {
            URL.revokeObjectURL(evidencePreview.dataset.objectUrl);
        }
        const objectUrl = URL.createObjectURL(file);
        evidencePreview.dataset.objectUrl = objectUrl;
        evidencePreview.src = objectUrl;
        evidencePreview.classList.remove('d-none');
        evidencePlaceholder.classList.add('d-none');
    });

    evidenceForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!activeEvidence || !evidenceFile.files || !evidenceFile.files[0]) {
            evidenceError.textContent = config.text?.choosePhoto || 'Please choose an image.';
            evidenceError.classList.remove('d-none');
            return;
        }

        const formData = new FormData();
        formData.append('employee_id', activeEvidence.employeeId);
        formData.append('date', dateInput.value);
        formData.append('photographic_evidence', evidenceFile.files[0]);
        evidenceSubmit.disabled = true;

        fetch(config.uploadUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': config.csrfToken
            },
            body: formData
        })
            .then(async function (response) {
                const result = await response.json();
                if (!response.ok) {
                    const validationMessage = result.errors
                        ? Object.values(result.errors).flat()[0]
                        : null;
                    throw new Error(validationMessage || result.message || config.text?.uploadFailed);
                }
                return result;
            })
            .then(function () {
                evidenceModal.hide();
                loadAttendanceList(currentPage);
            })
            .catch(function (error) {
                evidenceError.textContent = error.message || config.text?.uploadFailed || 'Failed to upload evidence photo.';
                evidenceError.classList.remove('d-none');
            })
            .finally(function () {
                evidenceSubmit.disabled = false;
            });
    });

    dateInput.addEventListener('change', function () {
        loadAttendanceList(1);
    });

    searchInput.addEventListener('input', function () {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(function () {
            loadAttendanceList(1);
        }, 250);
    });

    pagination.addEventListener('click', function (event) {
        const button = event.target.closest('[data-page]');
        if (button && !button.disabled) {
            loadAttendanceList(Number(button.dataset.page));
        }
    });

    loadAttendanceList(1);
});
