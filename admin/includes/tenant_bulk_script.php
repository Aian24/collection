<script>
$(document).ready(function () {
    function escHtml(str) {
        return $('<div>').text(str == null ? '' : String(str)).html();
    }

    function syncTemplateLinks() {
        const branch = $('#bulkUpdateBranch').val() || '';
        const rawType = $('#updateType').val() || 'auto';
        const templateType = rawType === 'auto' ? 'rent' : rawType;
        const disabled = !branch;
        $('#downloadTemplateXlsx, #downloadTemplateCsv').toggleClass('disabled', disabled);
        if (!disabled) {
            $('#downloadTemplateXlsx').attr('href', `export_tenant_template.php?branch=${encodeURIComponent(branch)}&type=${encodeURIComponent(templateType)}&format=xlsx`);
            $('#downloadTemplateCsv').attr('href', `export_tenant_template.php?branch=${encodeURIComponent(branch)}&type=${encodeURIComponent(templateType)}&format=csv`);
        } else {
            $('#downloadTemplateXlsx, #downloadTemplateCsv').attr('href', '#');
        }
    }

    function toggleArchiveOption(effectiveType) {
        const showArchive = (!effectiveType || effectiveType === 'auto' || effectiveType === 'rent');
        $('#archiveMissingWrap').toggleClass('d-none', !showArchive);
    }

    $('#updateType, #bulkUpdateBranch').on('change', function () {
        toggleArchiveOption($('#updateType').val());
        syncTemplateLinks();
        if ($('#bulkUpdateCsvFile')[0] && $('#bulkUpdateCsvFile')[0].files.length > 0) {
            runBulkDryRun();
        }
    });
    toggleArchiveOption($('#updateType').val());
    syncTemplateLinks();

    $('#signMode, #sheetSelect').on('change', function () {
        if ($('#bulkUpdateCsvFile')[0] && $('#bulkUpdateCsvFile')[0].files.length > 0) {
            runBulkDryRun();
        }
    });

    function resetBulkModalUI() {
        $('#bulkUpdateFileName').text('Click to browse or drag & drop CSV / XLS / XLSX file');
        $('#bulkUpdateFileIcon').removeClass('fa-file-excel text-success').addClass('fa-cloud-upload-alt text-primary');
        $('.custom-file-dropzone').css({'border-color': '#4e73df', 'background': ''});
        $('#sheetSelect').prop('disabled', true).html('<option value="">Upload a file first...</option>');
        $('#bulkUpdatePreview').addClass('d-none');
        $('#previewDetectedBadges, #dryRunSummaryBadges').empty();
        $('#previewBtn, #bulkUpdateBtn').prop('disabled', true);
    }

    function runBulkDryRun() {
        const fileInput = $('#bulkUpdateCsvFile')[0];
        const branch = $('#bulkUpdateBranch').val();
        if (!fileInput || !fileInput.files.length || !branch) {
            return;
        }
        const formData = new FormData($('#bulkUpdateForm')[0]);
        formData.set('bulkUpdateBranch', branch);
        formData.set('dry_run', '1');

        $('#bulkUpdatePreview').removeClass('d-none');
        $('#dryRunSummaryBadges').html('<span class="badge badge-info"><i class="fas fa-spinner fa-spin mr-1"></i> Checking changes...</span>');
        $('#previewBtn, #bulkUpdateBtn').prop('disabled', true);

        $.ajax({
            url: 'bulk_update_tenants.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function (res) {
                const data = typeof res === 'string' ? JSON.parse(res) : res;
                if (!data || !data.success) {
                    const msg = (data && data.message) ? data.message : 'Unable to parse file.';
                    $('#dryRunSummaryBadges').html(`<span class="badge badge-danger">${escHtml(msg)}</span>`);
                    $('#previewBtn').prop('disabled', false);
                    return;
                }

                const effType = data.updateType || 'rent';
                const effSign = data.signMode || 'accounting';
                toggleArchiveOption(effType);

                const typeNice = effType === 'electricity' ? 'Electricity' : (effType === 'water' ? 'Water' : 'Rent Master');
                const signNice = (effSign === 'invert' || effSign === 'ledger') ? 'Legacy Signs (Inverted)' : 'Excel Signs (+ = Debt, ()/- = Overpay)';

                $('#previewDetectedBadges').html(`
                    <span class="badge badge-info">${escHtml(data.sheetTitle || 'Sheet 1')}</span>
                    <span class="badge badge-dark">${data.autoDetectedType ? 'Auto: ' : ''}${escHtml(typeNice)}</span>
                    <span class="badge badge-secondary">${data.autoDetectedSign ? 'Auto: ' : ''}${escHtml(signNice)}</span>
                `);

                const updates = data.previewUpdates || [];
                const inserts = data.previewInserts || [];
                const missing = data.previewMissing || [];
                const errors  = data.errors || [];
                const noChg   = data.no_change || 0;

                $('#dryRunSummaryBadges').html(`
                    <span class="badge badge-primary">Updates: ${updates.length}</span>
                    <span class="badge badge-success">New: ${inserts.length}</span>
                    <span class="badge badge-secondary">Unchanged: ${noChg}</span>
                    <span class="badge badge-warning">Not in File: ${missing.length}</span>
                    ${errors.length ? `<span class="badge badge-danger">Errors: ${errors.length}</span>` : ''}
                `);

                $('#cntUpdates').text(updates.length);
                $('#cntInserts').text(inserts.length);
                $('#cntMissing').text(missing.length);
                $('#cntErrors').text(errors.length);

                const uBody = $('#dryRunUpdatesBody').empty();
                if (updates.length === 0) {
                    uBody.append('<tr><td colspan="3" class="text-center text-muted py-2">No field changes detected.</td></tr>');
                } else {
                    updates.forEach(item => {
                        const diffHtml = (item.changes || []).map(ch =>
                            `<div><strong>${escHtml(ch.field)}:</strong> <span class="text-muted">${escHtml(ch.old)}</span> &rarr; <span class="text-primary font-weight-bold">${escHtml(ch.new)}</span></div>`
                        ).join('');
                        uBody.append(`<tr><td><code>${escHtml(item.spacecode)}</code></td><td>${escHtml(item.tenantname)}</td><td>${diffHtml}</td></tr>`);
                    });
                }

                const iBody = $('#dryRunInsertsBody').empty();
                if (inserts.length === 0) {
                    iBody.append('<tr><td colspan="5" class="text-center text-muted py-2">No new stalls to insert.</td></tr>');
                } else {
                    inserts.forEach(item => {
                        iBody.append(`<tr><td><code>${escHtml(item.spacecode)}</code></td><td>${escHtml(item.tenantname)}</td><td>${escHtml(item.daily)}</td><td>${escHtml(item.rentbal)}</td><td>${escHtml(item.runningbal)}</td></tr>`);
                    });
                }

                const mBody = $('#dryRunMissingBody').empty();
                if (missing.length === 0) {
                    mBody.append('<tr><td colspan="3" class="text-center text-muted py-2">All active DB stalls are included in the file.</td></tr>');
                } else {
                    missing.forEach(item => {
                        mBody.append(`<tr><td><code>${escHtml(item.spacecode)}</code></td><td>${escHtml(item.tenantname)}</td><td>${escHtml(item.daily)}</td></tr>`);
                    });
                }

                const eBody = $('#dryRunErrorsBody').empty();
                if (errors.length === 0) {
                    eBody.html('<div class="text-success"><i class="fas fa-check mr-1"></i>No errors detected.</div>');
                } else {
                    eBody.html(errors.map(er => `<div>&bull; ${escHtml(er)}</div>`).join(''));
                }

                $('#previewBtn, #bulkUpdateBtn').prop('disabled', false);
            },
            error: function (xhr, status, err) {
                $('#dryRunSummaryBadges').html(`<span class="badge badge-danger">Preview failed: ${escHtml(err)}</span>`);
                $('#previewBtn').prop('disabled', false);
            }
        });
    }

    $('#bulkUpdateCsvFile').on('change', function () {
        const file = this.files[0];
        if (!file) {
            resetBulkModalUI();
            return;
        }
        const allowedExtensions = ['.csv', '.xls', '.xlsx'];
        const ext = file.name.toLowerCase().substring(file.name.lastIndexOf('.'));
        if (!allowedExtensions.includes(ext)) {
            Swal.fire({ icon: 'error', title: 'Invalid File Type', text: 'Please select a CSV, XLS, or XLSX file', confirmButtonColor: '#dc3545' });
            this.value = '';
            resetBulkModalUI();
            return;
        }
        if (file.size > 50 * 1024 * 1024) {
            Swal.fire({ icon: 'error', title: 'File Too Large', text: 'File size should not exceed 50MB', confirmButtonColor: '#dc3545' });
            this.value = '';
            resetBulkModalUI();
            return;
        }

        const sizeFormatted = (file.size / 1024).toFixed(1) + ' KB';
        $('#bulkUpdateFileName').html(`<span class="text-success font-weight-bold"><i class="fas fa-check-circle mr-1"></i> ${escHtml(file.name)}</span> <span class="text-muted small">(${sizeFormatted})</span>`);
        $('#bulkUpdateFileIcon').removeClass('fa-cloud-upload-alt text-primary').addClass('fa-file-excel text-success');
        $('.custom-file-dropzone').css({'border-color': '#1cc88a', 'background': '#f0fff4'});

        const inspectFd = new FormData();
        inspectFd.append('bulkUpdateCsvFile', file);
        $.ajax({
            url: 'bulk_update_inspect.php',
            type: 'POST',
            data: inspectFd,
            processData: false,
            contentType: false,
            success: function (res) {
                const info = typeof res === 'string' ? JSON.parse(res) : res;
                if (info && info.success && Array.isArray(info.sheetNames) && info.sheetNames.length > 0) {
                    const sel = $('#sheetSelect').empty().prop('disabled', false);
                    info.sheetNames.forEach((name, idx) => {
                        sel.append(`<option value="${idx}">${idx + 1}. ${escHtml(name)}</option>`);
                    });
                    sel.val(String(info.defaultSheetIndex ?? 0));
                }
                runBulkDryRun();
            },
            error: function () {
                runBulkDryRun();
            }
        });
    });

    $('#previewBtn').on('click', function () {
        runBulkDryRun();
    });

    $('#bulkUpdateForm').on('submit', function (e) {
        e.preventDefault();
        const fileInput = $('#bulkUpdateCsvFile')[0];
        if (!fileInput || !fileInput.files.length) {
            Swal.fire({ icon: 'warning', title: 'Missing File', text: 'Please select a CSV, XLS, or XLSX file.' });
            return;
        }
        const branch = $('#bulkUpdateBranch').val();
        if (!branch) {
            Swal.fire({ icon: 'warning', title: 'Missing Branch', text: 'Please select a branch.' });
            return;
        }
        const uType = $('#updateType').val();
        const typeLabel = uType === 'auto' ? 'Auto-Detected' : (uType === 'electricity' ? 'Electricity' : (uType === 'water' ? 'Water' : 'Rent / Tenant Master'));
        const sheetLabel = $('#sheetSelect option:selected').text() || 'Active Sheet';
        const sMode = $('#signMode').val();
        const signLabel = sMode === 'auto' ? 'Excel Standard (+ = Debt, ()/- = Overpay)' : ((sMode === 'invert' || sMode === 'ledger') ? 'Invert Legacy Signs' : 'Client Excel Format');
        const archText = ((uType === 'rent' || uType === 'auto') && $('#archiveMissingCheckbox').is(':checked')) ? '<br><span class="text-warning font-weight-bold">Warning: Stalls missing from this sheet will be archived.</span>' : '';

        Swal.fire({
            title: `Apply Bulk ${typeLabel} Update?`,
            html: `Branch: <strong>${escHtml(branch.toUpperCase())}</strong><br>Sheet: <strong>${escHtml(sheetLabel)}</strong><br>Signs: <strong>${escHtml(signLabel)}</strong>${archText}`,
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#0d6efd',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Yes, apply changes!'
        }).then((result) => {
            if (!result.isConfirmed) return;

            $('#bulkUpdateModal').modal('hide');
            $('#processingModal').modal('show');
            const fd = new FormData(this);
            fd.set('bulkUpdateBranch', branch);
            fd.set('dry_run', '0');

            $.ajax({
                url: 'bulk_update_tenants.php',
                type: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                timeout: 300000,
                success: function (response) {
                    $('#processingModal').modal('hide');
                    try {
                        const r = typeof response === 'string' ? JSON.parse(response) : response;
                        if (r.success) {
                            let html = `<div class="text-center">
                                <h5 class="text-success mb-3"><i class="fas fa-check-circle mr-2"></i>Bulk Update Completed!</h5>
                                <div class="row text-center mb-3">
                                    <div class="col-3"><strong class="text-primary">${r.updated || 0}</strong><br><small>Updated</small></div>
                                    <div class="col-3"><strong class="text-success">${r.inserted || 0}</strong><br><small>Inserted</small></div>
                                    <div class="col-3"><strong class="text-warning">${r.archived || 0}</strong><br><small>Archived</small></div>
                                    <div class="col-3"><strong class="text-secondary">${r.skipped || 0}</strong><br><small>Skipped</small></div>
                                </div>`;
                            if (r.errors && r.errors.length > 0) {
                                html += `<div class="alert alert-warning text-left small"><strong>Notices (${r.errors.length}):</strong><br>${r.errors.slice(0, 5).map(escHtml).join('<br>')}</div>`;
                            }
                            html += `<button type="button" class="btn btn-outline-primary btn-sm mt-2" onclick="location.reload()"><i class="fas fa-sync-alt mr-1"></i>Refresh Table</button></div>`;
                            showResultModal('Success', html, 'success');
                        } else {
                            showResultModal('Error', `<div class="text-danger">${escHtml(r.message || 'Unknown error')}</div>`, 'danger');
                        }
                    } catch (err) {
                        showResultModal('Error', '<div class="text-danger">Error parsing server response.</div>', 'danger');
                    }
                },
                error: function (xhr, status, err) {
                    $('#processingModal').modal('hide');
                    showResultModal('Network Error', `<div class="text-danger">${escHtml(err)}</div>`, 'danger');
                }
            });
        });
    });

    $('#bulkUpdateModal').on('hidden.bs.modal', function () {
        $('#bulkUpdateCsvFile').val('');
        resetBulkModalUI();
    });

    window.showResultModal = function (title, content, type) {
        const header = $('#resultModalHeader');
        header.removeClass('bg-success bg-danger bg-warning bg-info').addClass(`bg-${type} text-white`);
        let icon = 'fas fa-info-circle';
        if (type === 'success') icon = 'fas fa-check-circle';
        else if (type === 'danger') icon = 'fas fa-exclamation-triangle';
        else if (type === 'warning') icon = 'fas fa-exclamation-circle';
        $('#resultModalLabel').html(`<i class="${icon} mr-2"></i>${escHtml(title)}`);
        $('#resultModalContent').html(content);
        $('#resultModal').modal('show');
    };

    $('#resultModalOkBtn, #resultModal .close').on('click', function () {
        $('#resultModal').modal('hide');
        location.reload();
    });

    // Allow leading negative sign for debt/balance fields in Add & Edit Tenant modals
    $(document).on('input', '.signed-decimal', function () {
        let value = String($(this).val() || '');
        const isNeg = value.trim().startsWith('-');
        value = value.replace(/[^0-9.]/g, '');
        value = value.replace(/\.{2,}/g, '.');
        value = value.replace(/^\./, '0.');
        if (value.includes('.')) {
            const parts = value.split('.');
            value = parts[0] + '.' + parts[1].substring(0, 2);
        }
        $(this).val((isNeg ? '-' : '') + value);
    });

    // Archive / Restore individual stall button
    $(document).on('click', '.btn-toggle-status', function () {
        const btn = $(this);
        const branch = btn.data('branch');
        const spacecode = btn.data('spacecode');
        const nextActive = parseInt(btn.data('next-active'), 10) === 1 ? 1 : 0;
        const actionLabel = nextActive === 1 ? 'Restore' : 'Archive';

        Swal.fire({
            title: `${actionLabel} Stall "${spacecode}"?`,
            text: nextActive === 1
                ? 'This stall will reappear in active POS dropdowns and Missing Days monitoring.'
                : 'Historical receipts are preserved, while the stall is hidden from active POS dropdowns and Missing Days alerts.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: nextActive === 1 ? '#10b981' : '#64748b',
            confirmButtonText: `Yes, ${actionLabel.toLowerCase()} it`
        }).then((res) => {
            if (!res.isConfirmed) return;
            $.post('toggle_tenant_status.php', { branch, spacecode, is_active: nextActive }, function (resp) {
                const r = typeof resp === 'string' ? JSON.parse(resp) : resp;
                if (r && r.success) {
                    location.reload();
                } else {
                    Swal.fire('Error', (r && r.message) ? r.message : 'Unable to update status.', 'error');
                }
            }).fail(function () {
                Swal.fire('Error', 'Network error while updating stall status.', 'error');
            });
        });
    });

    // Segmented Status Filter Pills (Active / Archived / All) for #tenantTable
    let currentTenantStatusFilter = 'active';
    if ($.fn.DataTable && $('#tenantTable').length && $.fn.DataTable.isDataTable('#tenantTable')) {
        $.fn.dataTable.ext.search.push(function (settings, data, dataIndex) {
            if (!settings.nTable || settings.nTable.id !== 'tenantTable') return true;
            if (currentTenantStatusFilter === 'all') return true;
            const rowNode = settings.aoData[dataIndex] ? settings.aoData[dataIndex].nTr : null;
            if (!rowNode) return true;
            return (rowNode.getAttribute('data-status') || 'active') === currentTenantStatusFilter;
        });
        $('#tenantTable').DataTable().draw();
    }

    $('.tenant-status-filter').on('click', function () {
        $('.tenant-status-filter').removeClass('active');
        $(this).addClass('active');
        currentTenantStatusFilter = $(this).data('status') || 'all';
        if ($.fn.DataTable && $.fn.DataTable.isDataTable('#tenantTable')) {
            $('#tenantTable').DataTable().draw();
        }
    });
});
</script>
