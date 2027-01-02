/**
 * Reusable zero-reload 3-state client-side table sorter for Gyanam Portal.
 *
 * Click 1: primary direction (asc for text, desc for number/percent/date, or custom dir)
 * Click 2: reverse direction
 * Click 3: reset to default original row order
 *
 * Usage:
 *   GyanamTableSort({
 *     table: '#myTable',
 *     cols: [
 *       { index: 0, type: 'text', dir: 'asc' },
 *       { index: 2, type: 'number', dir: 'desc' },
 *       { index: 3, type: 'percent', dir: 'desc' },
 *       { index: 5, type: 'date', dir: 'desc' },
 *     ],
 *     rowSelector: 'tr', // optional
 *     afterSort: () => {} // optional (e.g. re-run client pagination)
 *   });
 */
(function (w) {
    function ensureStyles() {
        if (document.getElementById('gyanam-table-sort-css')) return;
        var st = document.createElement('style');
        st.id = 'gyanam-table-sort-css';
        st.textContent = [
            '.gsort-btn {',
            '  display: inline-flex;',
            '  align-items: center;',
            '  gap: 0.3rem;',
            '  background: none;',
            '  border: none;',
            '  padding: 0;',
            '  margin: 0;',
            '  font: inherit;',
            '  text-transform: inherit;',
            '  letter-spacing: inherit;',
            '  color: inherit;',
            '  cursor: pointer;',
            '  white-space: nowrap;',
            '  transition: color 0.15s ease;',
            '}',
            '.gsort-btn:hover, .gsort-btn.active { color: #4338ca; }',
            '.gsort-arrow { font-size: 0.72rem; font-weight: 800; opacity: 0.42; line-height: 1; }',
            '.gsort-btn:hover .gsort-arrow, .gsort-btn.active .gsort-arrow { opacity: 1; }'
        ].join('\n');
        document.head.appendChild(st);
    }

    var MONTHS = {
        jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5,
        jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11
    };

    function parseDateVal(str) {
        var s = String(str || '').replace(/\s+/g, ' ').trim();
        if (!s || s === '—' || s === '-') return 0;

        // ISO: YYYY-MM-DD [HH:MM[:SS]]
        var iso = s.match(/(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{1,2}):(\d{2}))?/);
        if (iso) {
            return new Date(
                parseInt(iso[1], 10),
                parseInt(iso[2], 10) - 1,
                parseInt(iso[3], 10),
                iso[4] ? parseInt(iso[4], 10) : 0,
                iso[5] ? parseInt(iso[5], 10) : 0
            ).getTime();
        }

        // Indian display: DD Mon YYYY [, HH:MM AM/PM]
        var dmy = s.match(/(\d{1,2})\s+([A-Za-z]{3})[A-Za-z]*[\s,]+(\d{4})(?:[\s,]+(\d{1,2}):(\d{2})\s*(AM|PM)?)?/i);
        if (dmy) {
            var mon = MONTHS[dmy[2].toLowerCase()];
            if (mon !== undefined) {
                var hr = dmy[4] ? parseInt(dmy[4], 10) : 0;
                var min = dmy[5] ? parseInt(dmy[5], 10) : 0;
                var ap = (dmy[6] || '').toUpperCase();
                if (ap === 'PM' && hr < 12) hr += 12;
                if (ap === 'AM' && hr === 12) hr = 0;
                return new Date(parseInt(dmy[3], 10), mon, parseInt(dmy[1], 10), hr, min).getTime();
            }
        }

        var t = Date.parse(s);
        return isNaN(t) ? 0 : t;
    }

    function parseNumVal(str) {
        var s = String(str || '').replace(/,/g, '').trim();
        if (!s || s === '—' || s === '-' || /all\s*paid/i.test(s)) return 0;
        var m = s.match(/-?\d+(?:\.\d+)?/);
        return m ? parseFloat(m[0]) : 0;
    }

    function parsePercentVal(str) {
        var s = String(str || '').replace(/,/g, '').trim();
        var pm = s.match(/(-?\d+(?:\.\d+)?)\s*%/);
        if (pm) return parseFloat(pm[1]);
        return parseNumVal(s);
    }

    function getCellValue(tr, col) {
        var td = tr.children[col.index];
        if (!td) return '';
        var raw;
        if (typeof col.value === 'function') {
            raw = col.value(td, tr);
        } else if (td.hasAttribute('data-sort-val')) {
            raw = td.getAttribute('data-sort-val');
        } else {
            raw = (td.textContent || '').replace(/\s+/g, ' ').trim();
        }
        var type = col.type || 'text';
        if (type === 'number') return parseNumVal(raw);
        if (type === 'percent') return parsePercentVal(raw);
        if (type === 'date') return parseDateVal(raw);
        return String(raw || '').trim();
    }

    function isDataRow(tr, rowSelector) {
        if (!tr || tr.tagName !== 'TR') return false;
        if (tr.classList.contains('atc-live-empty') || tr.classList.contains('live-empty')) return false;
        if (tr.id === 'invNoMatchRow' || tr.id === 'invEmptyRow') return false;
        if (tr.querySelector('td[colspan]')) return false;
        if (rowSelector && !tr.matches(rowSelector)) return false;
        return true;
    }

    function GyanamTableSort(opts) {
        if (!opts || !opts.table || !Array.isArray(opts.cols) || !opts.cols.length) return;
        var tbl = (typeof opts.table === 'string') ? document.querySelector(opts.table) : opts.table;
        if (!tbl) return;
        var tbody = tbl.tBodies && tbl.tBodies[0] ? tbl.tBodies[0] : tbl.querySelector('tbody');
        var thead = tbl.tHead || tbl.querySelector('thead');
        if (!tbody || !thead) return;
        var headerRow = thead.rows[thead.rows.length - 1];
        if (!headerRow) return;

        ensureStyles();

        // Stamp original order on every sortable data row once
        var allRows = Array.from(tbody.children).filter(function (tr) { return isDataRow(tr, opts.rowSelector); });
        if (allRows.length < 2) return;
        allRows.forEach(function (tr, i) {
            if (!tr.hasAttribute('data-gsort-idx')) tr.setAttribute('data-gsort-idx', String(i));
        });

        var state = { index: null, dir: null };
        var buttons = [];

        function updateIndicators() {
            buttons.forEach(function (b) {
                var active = state.index !== null && b.colIndex === state.index;
                b.el.classList.toggle('active', active);
                b.arrow.textContent = active ? (state.dir === 'asc' ? '↑' : '↓') : '↕';
            });
        }

        function applySort(col) {
            var rows = Array.from(tbody.children).filter(function (tr) { return isDataRow(tr, opts.rowSelector); });
            var trailing = Array.from(tbody.children).filter(function (tr) { return !isDataRow(tr, opts.rowSelector); });
            var defDir = col.dir || (col.type && col.type !== 'text' ? 'desc' : 'asc');
            var altDir = defDir === 'asc' ? 'desc' : 'asc';

            if (state.index !== col.index) {
                state = { index: col.index, dir: defDir };
            } else if (state.dir === defDir) {
                state = { index: col.index, dir: altDir };
            } else {
                state = { index: null, dir: null };
            }

            updateIndicators();

            rows.sort(function (a, b) {
                var ia = parseInt(a.getAttribute('data-gsort-idx') || '0', 10);
                var ib = parseInt(b.getAttribute('data-gsort-idx') || '0', 10);
                if (state.index === null) return ia - ib;

                var mul = state.dir === 'asc' ? 1 : -1;
                var va = getCellValue(a, col);
                var vb = getCellValue(b, col);
                var type = col.type || 'text';
                var cmp = 0;
                if (type === 'number' || type === 'percent' || type === 'date') {
                    cmp = (va === vb) ? 0 : (va < vb ? -1 : 1);
                } else {
                    cmp = String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
                }
                return cmp !== 0 ? cmp * mul : ia - ib;
            });

            rows.forEach(function (r) { tbody.appendChild(r); });
            trailing.forEach(function (r) { tbody.appendChild(r); });

            if (typeof opts.afterSort === 'function') {
                opts.afterSort(state);
            }
        }

        opts.cols.forEach(function (col) {
            var th = headerRow.children[col.index];
            if (!th || th.querySelector('.gsort-btn')) return;
            var label = (th.textContent || '').replace(/\s+/g, ' ').trim();
            if (!label) return;

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'gsort-btn';
            btn.title = 'Sort by ' + label + ' (click 3× to reset)';

            var txt = document.createElement('span');
            txt.textContent = label;
            var arrow = document.createElement('span');
            arrow.className = 'gsort-arrow';
            arrow.textContent = '↕';

            btn.appendChild(txt);
            btn.appendChild(arrow);
            btn.addEventListener('click', function () { applySort(col); });

            th.textContent = '';
            th.appendChild(btn);
            buttons.push({ colIndex: col.index, el: btn, arrow: arrow });
        });
    }

    w.GyanamTableSort = GyanamTableSort;
})(window);
