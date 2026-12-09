/* Copyright (C) 2024-2026 Ondulab
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * OCR AI Invoice - JavaScript
 * Supporte le mode simple (1 fichier) et batch (plusieurs fichiers)
 */
document.addEventListener('DOMContentLoaded', function() {
    var dropZone = document.getElementById('drop-zone');
    var fileInput = document.getElementById('invoice-file');
    var analyzeBtn = document.getElementById('analyze-btn');
    var fileInfo = document.getElementById('file-info');
    var fileName = document.getElementById('file-name');
    var fileSize = document.getElementById('file-size');
    var loadingIndicator = document.getElementById('loading-indicator');
    var uploadForm = document.getElementById('ocrainvoice-upload-form');

    if (!dropZone || !fileInput) return;

    // Activer le mode multiple
    fileInput.setAttribute('multiple', 'multiple');

    // Click sur la zone = ouvrir le sélecteur
    dropZone.addEventListener('click', function(e) {
        if (e.target !== fileInput) {
            fileInput.click();
        }
    });

    // Drag & Drop
    ['dragenter', 'dragover'].forEach(function(eventName) {
        dropZone.addEventListener(eventName, function(e) {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.add('dragover');
        });
    });

    ['dragleave', 'drop'].forEach(function(eventName) {
        dropZone.addEventListener(eventName, function(e) {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.remove('dragover');
        });
    });

    dropZone.addEventListener('drop', function(e) {
        var files = e.dataTransfer.files;
        if (files.length > 0) {
            fileInput.files = files;
            handleFilesSelect(files);
        }
    });

    // Sélection fichier classique
    fileInput.addEventListener('change', function() {
        if (this.files.length > 0) {
            handleFilesSelect(this.files);
        }
    });

    function handleFilesSelect(files) {
        var validTypes = ['application/pdf', 'image/jpeg', 'image/png'];
        var validFiles = [];

        for (var i = 0; i < files.length; i++) {
            if (validTypes.indexOf(files[i].type) === -1) {
                alert('Fichier ignoré (type non supporté): ' + files[i].name);
                continue;
            }
            if (files[i].size > 20 * 1024 * 1024) {
                alert('Fichier ignoré (trop volumineux): ' + files[i].name);
                continue;
            }
            validFiles.push(files[i]);
        }

        if (validFiles.length === 0) return;

        // Afficher les infos
        if (validFiles.length === 1) {
            fileName.textContent = validFiles[0].name;
            fileSize.textContent = formatFileSize(validFiles[0].size);
        } else {
            var totalSize = 0;
            for (var j = 0; j < validFiles.length; j++) totalSize += validFiles[j].size;
            fileName.textContent = validFiles.length + ' fichiers selectionnes';
            fileSize.textContent = 'Total: ' + formatFileSize(totalSize);
        }
        fileInfo.style.display = 'block';

        // Activer le bouton
        analyzeBtn.disabled = false;
        analyzeBtn.style.opacity = '1';
        if (validFiles.length > 1) {
            analyzeBtn.innerHTML = 'Analyser ' + validFiles.length + ' fichiers avec Claude AI';
        }

        // Changer le visuel de la zone
        dropZone.querySelector('.upload-content').style.opacity = '0.5';
    }

    function formatFileSize(bytes) {
        if (bytes < 1024) return bytes + ' octets';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' Ko';
        return (bytes / (1024 * 1024)).toFixed(1) + ' Mo';
    }

    // Soumission du formulaire
    if (uploadForm) {
        uploadForm.addEventListener('submit', function(e) {
            var files = fileInput.files;

            // Mode batch : > 1 fichier → AJAX séquentiel
            if (files.length > 1) {
                e.preventDefault();
                startBatchAnalysis(files);
                return;
            }

            // Mode simple : 1 fichier → soumission classique
            if (analyzeBtn) {
                analyzeBtn.disabled = true;
                analyzeBtn.textContent = 'Analyse en cours...';
            }
            if (loadingIndicator) {
                loadingIndicator.style.display = 'block';
            }
        });
    }

    /**
     * Mode batch : upload et analyse séquentielle via AJAX
     */
    function startBatchAnalysis(files) {
        var importType = 'invoice';
        var typeInput = document.querySelector('input[name="import_type"]');
        if (typeInput) importType = typeInput.value;

        var token = '';
        var tokenInput = document.querySelector('input[name="token"]');
        if (tokenInput) token = tokenInput.value;

        // Remplacer le contenu de la zone par une barre de progression
        var container = dropZone.parentNode;
        dropZone.style.display = 'none';
        fileInfo.style.display = 'none';
        analyzeBtn.style.display = 'none';
        if (loadingIndicator) loadingIndicator.style.display = 'none';

        var progressDiv = document.createElement('div');
        progressDiv.id = 'batch-progress';
        progressDiv.innerHTML = '<h3>Analyse batch en cours...</h3>' +
            '<div id="batch-progress-bar" style="background:#e0e0e0; border-radius:4px; height:24px; margin:15px 0; overflow:hidden;">' +
            '<div id="batch-progress-fill" style="background:#4CAF50; height:100%; width:0%; transition:width 0.3s; text-align:center; color:white; line-height:24px; font-size:12px;">0%</div>' +
            '</div>' +
            '<div id="batch-status" style="margin-top:10px;"></div>' +
            '<div id="batch-log" style="margin-top:10px; max-height:300px; overflow-y:auto; font-size:12px;"></div>';
        container.insertBefore(progressDiv, container.firstChild);

        var fileList = [];
        for (var i = 0; i < files.length; i++) {
            fileList.push(files[i]);
        }

        var current = 0;
        var total = fileList.length;
        var results = [];

        function analyzeNext() {
            if (current >= total) {
                // Terminé - rediriger vers la vue batch
                document.getElementById('batch-status').innerHTML =
                    '<strong style="color:green">Analyse terminee. Redirection...</strong>';
                setTimeout(function() {
                    window.location.href = window.location.pathname + '?step=2&batch=1&import_type=' + encodeURIComponent(importType);
                }, 500);
                return;
            }

            var file = fileList[current];
            var pct = Math.round((current / total) * 100);
            document.getElementById('batch-progress-fill').style.width = pct + '%';
            document.getElementById('batch-progress-fill').textContent = pct + '%';
            document.getElementById('batch-status').innerHTML =
                '<strong>Analyse ' + (current + 1) + '/' + total + ' : ' + escapeHtml(file.name) + '</strong>' +
                '<br>Envoi et analyse OCR en cours...';

            var formData = new FormData();
            formData.append('action', 'analyze_ajax');
            formData.append('token', token);
            formData.append('import_type', importType);
            formData.append('invoice_pdf', file);
            formData.append('batch_index', current);

            var xhr = new XMLHttpRequest();
            xhr.open('POST', window.location.pathname, true);
            xhr.onload = function() {
                var logDiv = document.getElementById('batch-log');
                if (xhr.status === 200) {
                    try {
                        var resp = JSON.parse(xhr.responseText);
                        results.push(resp);
                        if (resp.success) {
                            logDiv.innerHTML += '<div style="color:green">' + escapeHtml(file.name) + ' : ' +
                                escapeHtml(resp.supplier_name || '?') + ' | ' + escapeHtml(resp.invoice_number || '?') +
                                ' | ' + escapeHtml(resp.amount_total || '0') + '€</div>';
                        } else {
                            logDiv.innerHTML += '<div style="color:red">' + escapeHtml(file.name) + ' : ' +
                                escapeHtml(resp.error || 'Erreur inconnue') + '</div>';
                        }
                    } catch(e) {
                        logDiv.innerHTML += '<div style="color:red">' + escapeHtml(file.name) + ' : Erreur parsing reponse</div>';
                    }
                } else {
                    logDiv.innerHTML += '<div style="color:red">' + escapeHtml(file.name) + ' : Erreur HTTP ' + xhr.status + '</div>';
                }
                current++;
                analyzeNext();
            };
            xhr.onerror = function() {
                var logDiv = document.getElementById('batch-log');
                logDiv.innerHTML += '<div style="color:red">' + escapeHtml(file.name) + ' : Erreur reseau</div>';
                current++;
                analyzeNext();
            };
            xhr.send(formData);
        }

        analyzeNext();
    }

    function escapeHtml(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // =============================================
    // Auto-calcul HT / TVA% / TTC
    // =============================================
    function parseNumber(val) {
        if (!val) return 0;
        // Remplacer virgule par point, supprimer espaces
        val = val.toString().replace(/\s/g, '').replace(',', '.');
        var n = parseFloat(val);
        return isNaN(n) ? 0 : n;
    }
    function formatNumber(n) {
        return n.toFixed(2).replace('.', ',');
    }

    var vatField = document.getElementById('vat_rate');
    var htField = document.getElementById('amount_untaxed');
    var ttcField = document.getElementById('amount_total');

    var qtyField = document.getElementById('ocr_qty');
    var puhtField = document.getElementById('ocr_pu_ht');

    if (vatField && htField && ttcField) {
        // Suivre quel champ a ete modifie en dernier
        var lastEdited = [];

        function trackEdit(fieldName) {
            lastEdited = lastEdited.filter(function(f) { return f !== fieldName; });
            lastEdited.push(fieldName);
            if (lastEdited.length > 5) lastEdited.shift();
        }

        // Synchroniser Qty x PU HT => Total HT
        function syncQtyPuHt(changedField) {
            if (!qtyField || !puhtField) return;
            var qty = parseNumber(qtyField.value);
            var puht = parseNumber(puhtField.value);
            var ht = parseNumber(htField.value);
            if (qty <= 0) qty = 1;

            if (changedField === 'qty' || changedField === 'puht') {
                // Qty ou PU HT modifie => recalculer Total HT
                if (puht > 0 && qty > 0) {
                    htField.value = formatNumber(qty * puht);
                }
            } else if (changedField === 'ht') {
                // Total HT modifie => recalculer PU HT
                if (ht > 0 && qty > 0) {
                    puhtField.value = formatNumber(ht / qty);
                }
            }
        }

        function autoCalc(changedField) {
            trackEdit(changedField);

            // D'abord synchroniser qty/puht/ht
            if (changedField === 'qty' || changedField === 'puht') {
                syncQtyPuHt(changedField);
            }

            var vat = parseNumber(vatField.value);
            var ht = parseNumber(htField.value);
            var ttc = parseNumber(ttcField.value);

            if (changedField === 'qty' || changedField === 'puht' || changedField === 'ht' || changedField === 'vat') {
                if (ht > 0 && vat >= 0) {
                    ttcField.value = formatNumber(ht * (1 + vat / 100));
                }
            }
            if (changedField === 'vat' && parseNumber(ttcField.value) > 0 && ht == 0) {
                htField.value = formatNumber(parseNumber(ttcField.value) / (1 + vat / 100));
                syncQtyPuHt('ht');
            }
            if (changedField === 'ttc') {
                if (ttc > 0 && vat >= 0 && (lastEdited.indexOf('ht') === -1 || lastEdited.indexOf('vat') > lastEdited.indexOf('ht'))) {
                    htField.value = formatNumber(ttc / (1 + vat / 100));
                    syncQtyPuHt('ht');
                } else if (ttc > 0 && ht > 0) {
                    var rate = ((ttc / ht) - 1) * 100;
                    vatField.value = formatNumber(rate);
                }
            }
            if (changedField === 'ht') {
                syncQtyPuHt('ht');
                // Recalculer TTC si TVA connue
                ht = parseNumber(htField.value);
                if (ht > 0 && vat >= 0) {
                    ttcField.value = formatNumber(ht * (1 + vat / 100));
                }
            }
        }

        vatField.addEventListener('input', function() { autoCalc('vat'); });
        htField.addEventListener('input', function() { autoCalc('ht'); });
        ttcField.addEventListener('input', function() { autoCalc('ttc'); });
        if (qtyField) qtyField.addEventListener('input', function() { autoCalc('qty'); });
        if (puhtField) puhtField.addEventListener('input', function() { autoCalc('puht'); });
    }

    // =============================================
    // Edition des lignes detaillees (ajouter/supprimer/recalculer)
    // =============================================
    var linesTable = document.getElementById('ocr-lines-table');
    if (linesTable) {
        // Recalcul du total d'une ligne (qty * unit_price) + somme totale
        function recalcLine(row) {
            var qtyInput = row.querySelector('.ocr-line-qty');
            var unitInput = row.querySelector('.ocr-line-unit');
            var totalInput = row.querySelector('.ocr-line-total');
            if (!qtyInput || !unitInput || !totalInput) return;
            var q = parseNumber(qtyInput.value);
            var u = parseNumber(unitInput.value);
            if (q <= 0) q = 1;
            var t = q * u;
            totalInput.value = formatNumber(t);
        }

        function recalcSum() {
            var rows = linesTable.querySelectorAll('.ocr-line-row');
            var sum = 0;
            for (var i = 0; i < rows.length; i++) {
                var t = parseNumber(rows[i].querySelector('.ocr-line-total').value);
                sum += t;
            }
            var sumEl = document.getElementById('ocr-lines-sum');
            if (sumEl) sumEl.textContent = formatNumber(sum);

            // Comparer avec le Total HT global
            var ht = parseNumber(htField ? htField.value : '0');
            var warn = document.getElementById('ocr-lines-warning');
            if (warn) {
                if (ht > 0 && Math.abs(sum - ht) > 0.05) {
                    warn.style.color = '#dc3545';
                    warn.innerHTML = '<strong>Attention :</strong> la somme des lignes (' + formatNumber(sum) + ') ne correspond pas au Total HT global (' + formatNumber(ht) + '). ' +
                        'Si vous validez, le module cr&eacute;era une <em>ligne unique</em> de ' + formatNumber(ht) + ' &euro; HT. ' +
                        'Pour utiliser les lignes d&eacute;taill&eacute;es, corrigez/supprimez les lignes en double pour que la somme &eacute;gale le Total HT.';
                } else if (ht > 0) {
                    warn.style.color = '#28a745';
                    warn.innerHTML = '<strong>OK :</strong> la somme des lignes correspond au Total HT global. Les lignes d&eacute;taill&eacute;es seront utilis&eacute;es.';
                } else {
                    warn.style.color = '';
                    warn.innerHTML = 'Astuce : modifiez Qt&eacute; ou P.U. HT pour recalculer la ligne. Supprimez les lignes en double si la somme diff&egrave;re du Total HT.';
                }
            }
        }

        // Delegation : input sur qty/unit_price
        linesTable.addEventListener('input', function(e) {
            if (e.target.classList.contains('ocr-line-qty') || e.target.classList.contains('ocr-line-unit')) {
                var row = e.target.closest('.ocr-line-row');
                if (row) recalcLine(row);
                recalcSum();
            }
        });

        // Delegation : delete
        linesTable.addEventListener('click', function(e) {
            var delBtn = e.target.closest('.ocr-line-delete');
            if (delBtn) {
                e.preventDefault();
                var row = delBtn.closest('.ocr-line-row');
                if (row && confirm('Supprimer cette ligne ?')) {
                    row.parentNode.removeChild(row);
                    recalcSum();
                }
                return;
            }
        });

        // Ajout d'une ligne
        var addBtn = document.getElementById('ocr-line-add');
        if (addBtn) {
            addBtn.addEventListener('click', function(e) {
                e.preventDefault();
                // Trouver le prochain index libre
                var rows = linesTable.querySelectorAll('.ocr-line-row');
                var maxIdx = -1;
                for (var i = 0; i < rows.length; i++) {
                    var idx = parseInt(rows[i].getAttribute('data-line-idx'), 10);
                    if (!isNaN(idx) && idx > maxIdx) maxIdx = idx;
                }
                var newIdx = maxIdx + 1;
                var tr = document.createElement('tr');
                tr.className = 'oddeven ocr-line-row';
                tr.setAttribute('data-line-idx', newIdx);
                tr.innerHTML =
                    '<td><input type="text" name="lines[' + newIdx + '][ref]" value="" size="8" class="flat"></td>' +
                    '<td><input type="text" name="lines[' + newIdx + '][label]" value="" size="40" class="flat"></td>' +
                    '<td class="right"><input type="text" name="lines[' + newIdx + '][qty]" value="1" size="4" class="flat right ocr-line-qty"></td>' +
                    '<td class="right"><input type="text" name="lines[' + newIdx + '][unit_price]" value="0,00" size="10" class="flat right ocr-line-unit"></td>' +
                    '<td class="right"><input type="text" name="lines[' + newIdx + '][vat_rate]" value="0" size="5" class="flat right">%</td>' +
                    '<td class="right"><input type="text" name="lines[' + newIdx + '][total_ht]" value="0,00" size="10" class="flat right ocr-line-total bold" readonly></td>' +
                    '<td class="right"><a href="#" class="ocr-line-delete" title="Supprimer cette ligne">[X]</a></td>';
                // Inserer avant la ligne "Ajouter"
                var addRow = addBtn.closest('tr');
                addRow.parentNode.insertBefore(tr, addRow);
                recalcSum();
            });
        }

        // Recalcul initial
        recalcSum();

        // Si l'utilisateur modifie le Total HT global, mettre a jour l'indicateur de comparaison
        if (htField) {
            htField.addEventListener('input', function() {
                setTimeout(recalcSum, 50);
            });
        }
    }
});

