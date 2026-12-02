document.addEventListener('DOMContentLoaded', () => {
    const openButton = document.getElementById('openShiftSettings');
    const saveButton = document.getElementById('saveDashboardShift');
    const modalElement = document.getElementById('shiftSettingsModal');

    if (!openButton || !saveButton || !modalElement || !window.bootstrap) return;

    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
    const showMessage = (message, type = 'light') => {
        if (typeof window.showAlertMsg === 'function') {
            window.showAlertMsg(message, type, 3500);
        } else {
            window.alert(message);
        }
    };

    openButton.addEventListener('click', () => modal.show());

    saveButton.addEventListener('click', async () => {
        const selectedShift = modalElement.querySelector('input[name="dashboard_shift_id"]:checked');
        if (!selectedShift) {
            showMessage('Silakan pilih shift terlebih dahulu.', 'error');
            return;
        }

        const originalText = saveButton.textContent;
        saveButton.disabled = true;
        saveButton.textContent = 'Menyimpan...';

        try {
            const response = await fetch(saveButton.dataset.url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({ shift_id: selectedShift.value }),
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Shift gagal diperbarui.');

            const shiftTime = `${result.data.time_start} - ${result.data.time_end}`;
            document.querySelectorAll('#dashboardShiftTime, .dashboard-shift-time-display').forEach((element) => {
                element.textContent = shiftTime;
            });
            modal.hide();
            showMessage(result.message || 'Shift berhasil diperbarui.');
        } catch (error) {
            showMessage(error.message || 'Shift gagal diperbarui.', 'error');
        } finally {
            saveButton.disabled = false;
            saveButton.textContent = originalText;
        }
    });
});
