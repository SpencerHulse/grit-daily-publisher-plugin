// Private standalone Google Apps Script. Run install once. Never share this project.
function install() {
    syncPublications();
    for (const trigger of ScriptApp.getProjectTriggers()) {
        if (trigger.getHandlerFunction() === 'syncPublications') ScriptApp.deleteTrigger(trigger);
    }
    ScriptApp.newTrigger('syncPublications').timeBased().everyMinutes(5).create();
}

function syncPublications() {
    const lock = LockService.getScriptLock();
    if (!lock.tryLock(1000)) return;
    try {
        const response = UrlFetchApp.fetch(GRIT.url, {
            method: 'post', headers: {'X-Grit-Log-Key': GRIT.key},
            followRedirects: false, muteHttpExceptions: true,
        });
        if (response.getResponseCode() !== 200) throw new Error('Check the dashboard URL and publication log access.');
        const {rows, receipt} = JSON.parse(response.getContentText());
        if (rows === null) return;
        if (!Array.isArray(rows) || !rows.length || !rows.every(row => Array.isArray(row) && row.length === 6)) {
            throw new Error('Unexpected publication log response.');
        }
        const props = PropertiesService.getScriptProperties();
        const book = SpreadsheetApp.openById(GRIT.sheet);
        const property = 'grit-tab-' + GRIT.sheet;
        const id = props.getProperty(property);
        let tab = book.getSheets().find(sheet => String(sheet.getSheetId()) === id);
        const digest = Utilities.base64Encode(Utilities.computeDigest(Utilities.DigestAlgorithm.SHA_256, JSON.stringify(rows)));
        if (!receipt && tab && digest === props.getProperty(property + '-digest') && tab.getLastRow() === rows.length) return;
        if (!tab) {
            const title = 'Grit Daily Publications';
            tab = book.insertSheet(book.getSheetByName(title) ? title + ' ' + Date.now() : title);
            props.setProperty(property, String(tab.getSheetId()));
            tab.setFrozenRows(1);
            tab.getRange(1, 1, 1, 6).setBackground('#1b35f5').setFontColor('#ffffff').setFontWeight('bold');
            tab.setColumnWidths(1, 6, 180);
            tab.setColumnWidth(1, 380);
            tab.setColumnWidths(5, 2, 290);
        }
        const previous = tab.getLastRow();
        const capacity = tab.getMaxRows();
        if (rows.length > capacity) tab.insertRowsAfter(capacity, rows.length - capacity);
        tab.getRange(1, 1, rows.length, 6).setValues(rows);
        if (previous > rows.length) tab.getRange(rows.length + 1, 1, previous - rows.length, 6).clearContent();
        SpreadsheetApp.flush();
        props.setProperty(property + '-digest', digest);
        if (receipt) {
            const confirmed = UrlFetchApp.fetch(GRIT.url, {
                method: 'post', headers: {'X-Grit-Log-Key': GRIT.key, 'X-Grit-Receipt': receipt},
                followRedirects: false, muteHttpExceptions: true,
            });
            if (![200, 409].includes(confirmed.getResponseCode())) throw new Error('Spreadsheet saved. Confirmation will retry on the next sync.');
        }
    } finally {
        lock.releaseLock();
    }
}
