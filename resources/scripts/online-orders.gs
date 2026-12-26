/**
 * Hands this shop's order sheet and its Fonepay mails to its accounting.
 *
 * It only reads: the sheet is opened by its id, and of the mail only what
 * Fonepay sent. It sends them to one address, your own accounting.
 *
 * Once: paste this at script.google.com, press Run on "start", and allow it.
 * To stop it: press Run on "stop", or switch it off in accounting.
 */
var ADDRESS = '__ADDRESS__';
var KEY = '__KEY__'; // Like a password. Don't share this script.
var SHEET = '__SHEET__';
var MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

function start() {
  stop();
  ScriptApp.newTrigger('read').timeBased().everyMinutes(30).create();
  read();
}

function stop() {
  ScriptApp.getProjectTriggers().forEach(function (t) { ScriptApp.deleteTrigger(t); });
}

function read() {
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(1000)) return;
  try {
    var ask = send({ask: true});
    if (!ask.read) { Logger.log('It is switched off in accounting, so nothing was read.'); return; }
    var from = new Date(ask.from + 'T00:00:00+05:45');
    var done = send({everything: ask.everything, tabs: tabs(from), mails: mails(from)});
    Logger.log('Orders ' + done.orders + ', payments ' + done.payments + ', entered ' + done.entered + (done.note ? '. ' + done.note : ''));
  } finally {
    lock.releaseLock();
  }
}

/** The tabs of the months since then, like "dec 2026", and always last month's, where statuses still change. */
function tabs(from) {
  var now = new Date();
  var first = Math.min(from.getFullYear() * 12 + from.getMonth(), now.getFullYear() * 12 + now.getMonth() - 1);
  return SpreadsheetApp.openById(SHEET).getSheets().filter(function (s) {
    var m = /^\s*([a-z]{3})[a-z]*\s+(\d{4})\s*$/i.exec(s.getName());
    var month = m ? MONTHS.indexOf(m[1].toLowerCase()) : -1;
    return month >= 0 && +m[2] * 12 + month >= first && s.getLastRow() > 0;
  }).map(function (s) {
    // Column C, the address, stays behind.
    return {name: s.getName().trim(), values: s.getRange(1, 1, s.getLastRow(), 10).getDisplayValues().map(function (r) { r[2] = ''; return r; })};
  });
}

function mails(from) {
  var out = [], page = 0, threads;
  // A day early, because Gmail searches by its own time zone.
  var day = Utilities.formatDate(new Date(from.getTime() - 864e5), 'UTC', 'yyyy/MM/dd');
  do {
    threads = GmailApp.search('from:noreply@fonepay.com after:' + day, page, 100);
    GmailApp.getMessagesForThreads(threads).forEach(function (messages) {
      messages.forEach(function (m) {
        if (m.getDate() >= from && /noreply@fonepay\.com/i.test(m.getFrom())) {
          out.push({from: m.getFrom(), sent_at: m.getDate().toISOString(), text: m.getPlainBody().replace(/\s+/g, ' ').slice(0, 600)});
        }
      });
    });
    page += 100;
  } while (threads.length === 100);
  return out;
}

function send(what) {
  var answer = UrlFetchApp.fetch(ADDRESS, {
    method: 'post', contentType: 'application/json', payload: JSON.stringify(what),
    headers: {Authorization: 'Bearer ' + KEY, Accept: 'application/json'}, muteHttpExceptions: true
  });
  if (answer.getResponseCode() !== 200) throw new Error('Accounting answered ' + answer.getResponseCode() + ': ' + answer.getContentText().slice(0, 200));
  return JSON.parse(answer.getContentText());
}
