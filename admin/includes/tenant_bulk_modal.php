    <!-- Bulk Update Modal (Auto-Detect Type & Sign, Sheet Picker, Server Dry-Run Diff Preview & Pre-Filled Template Export) -->
    <div class="modal fade" id="bulkUpdateModal" tabindex="-1" aria-labelledby="bulkUpdateModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <form method="post" action="bulk_update_tenants.php" enctype="multipart/form-data" id="bulkUpdateForm">
                <div class="modal-content">
                    <div class="modal-header bg-info text-white py-2 px-3">
                        <h5 class="modal-title" id="bulkUpdateModalLabel"><i class="fas fa-upload mr-2"></i> Bulk Update Tenants (CSV / Excel)</h5>
                        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body p-3">
                        <!-- Top Bar: Branch + Pre-Filled Template Export -->
                        <div class="d-flex flex-wrap align-items-center justify-content-between mb-3 p-2 rounded border" style="background: var(--card-subtle); gap: 8px;">
                            <div class="d-flex align-items-center" style="gap: 8px;">
                                <span class="small font-weight-bold text-uppercase text-muted mb-0">Branch:</span>
                                <?php if (!empty($branch)): ?>
                                    <span class="badge badge-primary px-2 py-1" style="font-size: 0.78rem;"><?= htmlspecialchars(strtoupper($branch)) ?></span>
                                    <select name="bulkUpdateBranch" id="bulkUpdateBranch" class="d-none" required>
                                        <option value="<?= htmlspecialchars($branch) ?>" selected><?= htmlspecialchars(strtoupper($branch)) ?></option>
                                    </select>
                                <?php else: ?>
                                    <select name="bulkUpdateBranch" id="bulkUpdateBranch" class="form-select" style="width: 170px;" required>
                                        <option value="">Select Branch</option>
                                        <?php foreach ($allowedTables as $table_name): ?>
                                            <option value="<?= htmlspecialchars($table_name) ?>"><?= htmlspecialchars(strtoupper($table_name)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
                            </div>
                            <div class="d-flex align-items-center" style="gap: 6px;">
                                <a href="#" id="downloadTemplateXlsx" class="btn btn-outline-success btn-sm font-weight-bold" target="_blank">
                                    <i class="fas fa-file-excel mr-1"></i> Pre-Filled Sheet (.xlsx)
                                </a>
                                <a href="#" id="downloadTemplateCsv" class="btn btn-outline-primary btn-sm font-weight-bold" target="_blank">
                                    <i class="fas fa-file-csv mr-1"></i> CSV
                                </a>
                            </div>
                        </div>

                        <!-- Balanced 3-Column Settings Grid -->
                        <div class="row mb-2">
                            <div class="col-md-4 mb-2">
                                <label for="updateType" class="form-label">Update Type</label>
                                <select name="updateType" id="updateType" class="form-select" required>
                                    <option value="auto" selected>Auto-Detect from File (Recommended)</option>
                                    <option value="rent">Rent / Tenant Master List (Full)</option>
                                    <option value="electricity">Electricity Only (Arrear + Balance)</option>
                                    <option value="water">Water Only (Arrear + Balance)</option>
                                </select>
                            </div>
                            <div class="col-md-4 mb-2">
                                <label for="signMode" class="form-label">Balance Sign Format</label>
                                <select name="signMode" id="signMode" class="form-select">
                                    <option value="auto" selected>Excel Standard (+ = Debt, ()/- = Overpay)</option>
                                    <option value="accounting">Client Excel (+ = Debt, ()/- = Overpay)</option>
                                    <option value="invert">Invert Legacy Signs (-/+ &rarr; +/-)</option>
                                </select>
                            </div>
                            <div class="col-md-4 mb-2" id="sheetSelectGroup">
                                <label for="sheetSelect" class="form-label">Workbook Sheet Tab</label>
                                <select name="sheetIndex" id="sheetSelect" class="form-select" disabled>
                                    <option value="">Upload a file first...</option>
                                </select>
                            </div>
                        </div>

                        <!-- Collapsible Format Guide -->
                        <div class="mb-2">
                            <a class="small font-weight-bold text-info" data-toggle="collapse" href="#bulkFormatGuideCollapse" role="button" aria-expanded="false" aria-controls="bulkFormatGuideCollapse">
                                <i class="fas fa-question-circle mr-1"></i> Expected Column Formats &amp; Auto-Detection Guide
                            </a>
                            <div class="collapse mt-2" id="bulkFormatGuideCollapse">
                                <div class="alert alert-light border small mb-0">
                                    <div class="mb-1"><strong>Auto-Detect:</strong> Automatically identifies Rent vs. Electricity vs. Water headers/filenames, chooses the latest Excel sheet tab, ignores category/total rows, and keeps Excel signs (<code>+</code> = owed debt, <code>()</code> / <code>-</code> = overpayment, <code>-</code> = 0.00).</div>
                                    <div><strong>Rent Master:</strong> <code>Tenant Name | Tenant Code | Space Code (Key) | Daily Rent | Rent Balance | Rent Arrear | Started Date</code></div>
                                    <div><strong>Elec / Water:</strong> <code>scode (Space Code) | sname | arrears | balance | total</code></div>
                                </div>
                            </div>
                        </div>

                        <!-- Compact Upload Dropzone -->
                        <div class="mb-2">
                            <label for="bulkUpdateCsvFile" class="custom-file-dropzone bulk-dropzone-compact d-block text-center mb-0">
                                <input type="file" name="bulkUpdateCsvFile" id="bulkUpdateCsvFile" class="d-none" accept=".csv,.xls,.xlsx" required>
                                <i class="fas fa-cloud-upload-alt text-primary fa-lg mb-1" id="bulkUpdateFileIcon"></i>
                                <div class="font-weight-bold text-gray-800 small" id="bulkUpdateFileName">Click to browse or drag &amp; drop CSV / XLS / XLSX file</div>
                            </label>
                        </div>

                        <!-- Optional Archive Missing Stalls -->
                        <div class="custom-control custom-checkbox mb-2" id="archiveMissingWrap">
                            <input type="checkbox" class="custom-control-input" id="archiveMissingCheckbox" name="archive_missing" value="1">
                            <label class="custom-control-label small text-secondary" for="archiveMissingCheckbox">
                                Archive active DB stalls missing from this Rent master sheet (preserves receipt history; hides stale stalls from POS &amp; Missing Days)
                            </label>
                        </div>

                        <!-- Server-Side Dry-Run Diff Preview -->
                        <div id="bulkUpdatePreview" class="d-none border rounded p-2" style="background: var(--card-subtle);">
                            <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap: 6px;">
                                <div class="d-flex flex-wrap align-items-center" style="gap: 6px;">
                                    <strong class="small text-dark"><i class="fas fa-search-plus text-info mr-1"></i> Dry-Run Preview</strong>
                                    <span id="previewDetectedBadges" class="d-inline-flex flex-wrap" style="gap: 4px;"></span>
                                </div>
                                <div id="dryRunSummaryBadges" class="d-flex flex-wrap" style="gap: 5px;"></div>
                            </div>

                            <ul class="nav nav-tabs nav-sm mb-2" id="dryRunTabs" role="tablist">
                                <li class="nav-item">
                                    <a class="nav-link active py-1 px-2 small font-weight-bold" data-toggle="tab" href="#tabUpdates" role="tab">Updates (<span id="cntUpdates">0</span>)</a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link py-1 px-2 small font-weight-bold" data-toggle="tab" href="#tabInserts" role="tab">New Stalls (<span id="cntInserts">0</span>)</a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link py-1 px-2 small font-weight-bold" data-toggle="tab" href="#tabMissing" role="tab">Not in File (<span id="cntMissing">0</span>)</a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link py-1 px-2 small font-weight-bold text-danger" data-toggle="tab" href="#tabErrors" role="tab">Errors (<span id="cntErrors">0</span>)</a>
                                </li>
                            </ul>

                            <div class="tab-content bg-white border rounded p-2" style="max-height: 220px; overflow-y: auto;">
                                <div class="tab-pane fade show active" id="tabUpdates" role="tabpanel">
                                    <table class="table table-sm table-bordered mb-0" style="font-size: 0.78rem;">
                                        <thead class="thead-light">
                                            <tr><th>Space Code</th><th>Tenant Name</th><th>Field Changes (Old &rarr; New)</th></tr>
                                        </thead>
                                        <tbody id="dryRunUpdatesBody"></tbody>
                                    </table>
                                </div>
                                <div class="tab-pane fade" id="tabInserts" role="tabpanel">
                                    <table class="table table-sm table-bordered mb-0" style="font-size: 0.78rem;">
                                        <thead class="thead-light">
                                            <tr><th>Space Code</th><th>Tenant Name</th><th>Daily</th><th>Rent Bal</th><th>Rent Arrear</th></tr>
                                        </thead>
                                        <tbody id="dryRunInsertsBody"></tbody>
                                    </table>
                                </div>
                                <div class="tab-pane fade" id="tabMissing" role="tabpanel">
                                    <table class="table table-sm table-bordered mb-0" style="font-size: 0.78rem;">
                                        <thead class="thead-light">
                                            <tr><th>Space Code</th><th>Existing DB Tenant Name</th><th>Daily</th></tr>
                                        </thead>
                                        <tbody id="dryRunMissingBody"></tbody>
                                    </table>
                                </div>
                                <div class="tab-pane fade" id="tabErrors" role="tabpanel">
                                    <div id="dryRunErrorsBody" class="small text-danger"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-info btn-sm" id="previewBtn" disabled><i class="fas fa-sync-alt mr-1"></i> Refresh Preview</button>
                        <button type="submit" class="btn btn-primary btn-sm font-weight-bold" id="bulkUpdateBtn" disabled>
                            <i class="fas fa-check-circle mr-1"></i> Confirm &amp; Process Update
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Processing Modal -->
    <div class="modal fade" id="processingModal" tabindex="-1" aria-labelledby="processingModalLabel" aria-hidden="true" data-backdrop="static" data-keyboard="false">
        <div class="modal-dialog modal-sm modal-dialog-centered">
            <div class="modal-content shadow-lg border-0" style="border-radius: 16px;">
                <div class="modal-body text-center p-4">
                    <div class="spinner-border text-primary mb-3" role="status" style="width: 3.5rem; height: 3.5rem; border-width: 0.3em;">
                        <span class="sr-only">Loading...</span>
                    </div>
                    <h5 class="modal-title font-weight-bold mb-2 text-gray-900" id="processingModalLabel">Processing Update...</h5>
                    <p class="text-muted small mb-3">Please wait while we validate and apply your changes.</p>
                    <div class="progress mb-2" style="width: 100%; height: 8px; border-radius: 10px;">
                        <div class="progress-bar progress-bar-striped progress-bar-animated bg-primary" role="progressbar" style="width: 100%"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Result Modal -->
    <div class="modal fade" id="resultModal" tabindex="-1" aria-labelledby="resultModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header" id="resultModalHeader">
                    <h5 class="modal-title" id="resultModalLabel">
                        <i class="fas fa-info-circle mr-2"></i>Result
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body text-center d-flex flex-column align-items-center justify-content-center" style="min-height: 150px;">
                    <div id="resultModalContent"></div>
                </div>
                <div class="modal-footer justify-content-center">
                    <button type="button" class="btn btn-primary" id="resultModalOkBtn">OK</button>
                </div>
            </div>
        </div>
    </div>
