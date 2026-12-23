/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

(function () {
    var DAY = 86400000;

    function el(tag, className, text) {
        var element = document.createElement(tag);
        element.className = className || '';
        if (text !== undefined) {
            element.textContent = text;
        }
        return element;
    }

    function shift(day, days) {
        return new Date(Date.parse(day + 'T00:00:00Z') + days * DAY).toISOString().slice(0, 10);
    }

    function daysBetween(from, to) {
        return Math.round((Date.parse(to + 'T00:00:00Z') - Date.parse(from + 'T00:00:00Z')) / DAY) + 1;
    }

    function number(value) {
        return window.CoreHome.NumberFormatter.formatNumber(value, 0);
    }

    function money(root, value) {
        return window.CoreHome.NumberFormatter.formatCurrency(value, root.getAttribute('data-currency'), 2);
    }

    function api(root, method, parameters) {
        parameters.idSite = root.getAttribute('data-idsite');
        return window.CoreHome.AjaxHelper.post({ module: 'API', method: 'RebelBackfillGoals.' + method }, parameters);
    }

    function tile(value, label) {
        var box = el('div', 'rebelBackfillNumber', value);
        box.appendChild(el('small', '', label));
        return box;
    }

    function drawPreview(root, preview) {
        var texts = root.rebelBackfill.texts;
        var result = root.querySelector('.rebelBackfillResult');
        var note = root.querySelector('.rebelBackfillNote');
        var bars = root.querySelector('.rebelBackfillBars');
        var examples = root.querySelector('.rebelBackfillExamples ul');
        var most = Math.max.apply(null, preview.days.map(function (day) {
            return day.conversions;
        }).concat(1));

        note.hidden = preview.is_complete && preview.conversions > 0;
        note.textContent = preview.is_complete ? texts.nothingToAdd : texts.previewIncomplete;
        result.hidden = !preview.conversions;

        var numbers = root.querySelector('.rebelBackfillNumbers');
        numbers.replaceChildren(tile(number(preview.conversions), texts.conversionsFound));
        if (preview.revenue) {
            numbers.appendChild(tile(money(root, preview.revenue), texts.revenue));
        }

        bars.replaceChildren();
        for (var day = preview.start_date; day <= preview.end_date; day = shift(day, 1)) {
            var found = preview.days.filter(function (one) {
                return one.date === day;
            })[0];
            var column = el('div', 'rebelBackfillBar');
            column.appendChild(el('span', '', number(found ? found.conversions : 0)));
            column.appendChild(el('i')).style.height = (found ? Math.max(2, 100 * found.conversions / most) : 0) + '%';
            column.appendChild(el('small', '', day.slice(5)));
            bars.appendChild(column);
        }

        examples.replaceChildren();
        preview.examples.forEach(function (example) {
            var item = el('li');
            var link = el('a', '', example.time);
            var where = 'idSite=' + preview.idsite + '&period=day&date=' + example.time.slice(0, 10);
            link.href = '?module=CoreHome&action=index&' + where + '#?' + where
                + '&category=General_Visitors&subcategory=Live_VisitorLog&segment=' + encodeURIComponent('visitId==' + example.idvisit);
            link.target = '_blank';
            link.rel = 'noreferrer noopener';
            item.appendChild(link);
            item.appendChild(el('code', '', example.matched));
            if (example.revenue) {
                item.appendChild(el('span', '', money(root, example.revenue)));
            }
            examples.appendChild(item);
        });
    }

    function drawRuns(root, runs) {
        var texts = root.rebelBackfill.texts;
        var list = root.querySelector('.rebelBackfillRuns');
        list.replaceChildren();
        if (!runs.length) {
            list.appendChild(el('p', 'rebelBackfillHint', texts.noRuns));
        }

        runs.forEach(function (run) {
            var row = el('div', 'rebelBackfillRun');
            row.setAttribute('data-status', run.status);

            var what = el('div');
            what.appendChild(el('strong', '', run.goal_name));
            what.appendChild(el('small', '', run.start_date + ' – ' + run.end_date + ' · ' + texts.by.replace('%s', run.login)));
            row.appendChild(what);

            var added = el('div', '', texts.conversionsAdded.replace('%s', number(run.conversions)) + (run.revenue ? ' · ' + money(root, run.revenue) : ''));
            if (run.progress !== null) {
                var progress = el('progress');
                progress.max = 100;
                progress.value = run.progress;
                added.appendChild(progress);
            }
            if (run.error) {
                added.appendChild(el('small', 'rebelBackfillError', run.error));
            }
            row.appendChild(added);

            row.appendChild(el('span', 'rebelBackfillStatus', texts['status' + run.status.charAt(0).toUpperCase() + run.status.slice(1)]));

            if (run.can_undo) {
                var undo = el('button', 'btn-flat rebelBackfillUndo', run.is_working ? texts.stopAndUndo : texts.undo);
                undo.type = 'button';
                undo.addEventListener('click', function () {
                    if (window.confirm(texts.confirmUndo.replace('%s', run.goal_name))) {
                        // Matomo shows why a request failed
                        api(root, 'undoRun', { idRun: run.idrun }).then(function () {
                            loadRuns(root);
                        }, function () {});
                    }
                });
                row.appendChild(undo);
            }
            list.appendChild(row);
        });
    }

    // Shows the runs, and works on the one that is not finished for as long as the page is open.
    function loadRuns(root) {
        var asked = ++root.rebelBackfill.asked;
        api(root, 'getRuns', {}).then(function work(runs) {
            if (asked !== root.rebelBackfill.asked || !root.isConnected) {
                return;
            }
            drawRuns(root, runs);
            var working = runs.filter(function (run) {
                return run.is_working;
            })[0];
            var add = root.querySelector('.rebelBackfillAdd');
            if (add) {
                add.disabled = !!working;
            }
            if (working) {
                // after a step that failed, leave the next try to the hourly task
                window.setTimeout(function () {
                    api(root, working.error ? 'getRun' : 'continueRun', { idRun: working.idrun }).then(function (run) {
                        work(runs.map(function (other) {
                            return other.idrun === run.idrun ? run : other;
                        }));
                    }, function () {
                        // the request failed: look again later, as after a step that failed
                        window.setTimeout(function () {
                            if (asked === root.rebelBackfill.asked) {
                                loadRuns(root);
                            }
                        }, 30000);
                    });
                }, working.error ? 30000 : 300);
            }
        });
    }

    function start(root) {
        root.rebelBackfill = { texts: JSON.parse(root.getAttribute('data-texts')), asked: 0 };
        var texts = root.rebelBackfill.texts;
        var add = root.querySelector('.rebelBackfillAdd');
        loadRuns(root);
        if (!add) {
            return;
        }

        var goal = root.querySelector('.rebelBackfillGoal');
        var from = root.querySelector('.rebelBackfillFrom');
        var to = root.querySelector('.rebelBackfillTo');
        var maxDays = Number(add.getAttribute('data-max-days'));
        if (goal.selectedOptions[0].disabled) {
            goal.value = (goal.querySelector('option:not([disabled])') || {}).value;
        }
        if (daysBetween(from.value, to.value) > maxDays) {
            from.value = shift(to.value, 1 - maxDays);
        }

        function label() {
            var days = from.value && to.value ? daysBetween(from.value, to.value) : 0;
            add.textContent = texts.addForDays.replace('%s', number(Math.max(days, 0)));
            add.disabled = add.disabled || !goal.value;
        }
        from.addEventListener('change', label);
        to.addEventListener('change', label);
        label();

        root.querySelector('.rebelBackfillPreview').addEventListener('click', function () {
            var day = root.querySelector('.rebelBackfillPreviewDay').value;
            var first = shift(day, 1 - Number(root.querySelector('.rebelBackfillPreviewDays').value));
            api(root, 'preview', {
                idGoal: goal.value,
                startDate: first < from.min ? from.min : first,
                endDate: day
            }).then(function (preview) {
                drawPreview(root, preview);
            });
        });

        add.addEventListener('click', function () {
            add.disabled = true;
            api(root, 'startBackfill', { idGoal: goal.value, startDate: from.value, endDate: to.value }).finally(function () {
                loadRuns(root);
            });
        });
    }

    // Matomo puts the widget in the page after it has loaded, and again when the date changes.
    function startAll() {
        document.querySelectorAll('.rebelBackfill:not([data-started])').forEach(function (root) {
            root.setAttribute('data-started', '1');
            start(root);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        startAll();
        new MutationObserver(startAll).observe(document.body, { childList: true, subtree: true });
    });
})();
