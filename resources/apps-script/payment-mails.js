/**
 * Packrs accounting: __TITLE__
 *
 * Looks every 15 minutes for the mails named in SEARCH and STATEMENTS, and for
 * nothing else, and sends what they say to Packrs accounting. It changes, sends and deletes
 * nothing in this mailbox.
 *
 * To start it: press Save, choose "start" above, press Run, and allow it.
 * To stop it: choose "stop" and press Run.
 */
const ADDRESS = '__ADDRESS__';
const KEY = '__KEY__';
const SENDER = '__SENDER__';
const SEARCH = '__SEARCH__';
const SUBJECTS = __SUBJECTS__;
const STATEMENTS = __STATEMENTS__;
const FIRST_DAY = '__FIRST_DAY__';

const BATCH = 100;
const LONGEST_RUN = 4 * 60 * 1000;
const HOUR = 60 * 60 * 1000;

function start() {
  stop();
  ScriptApp.newTrigger('look').timeBased().everyMinutes(15).create();
  look();
}

function stop() {
  ScriptApp.getProjectTriggers().forEach((t) => ScriptApp.deleteTrigger(t));
}

function look() {
  const lock = LockService.getScriptLock();
  if (!lock.tryLock(1000)) return;
  try {
    const began = Date.now();
    const kept = PropertiesService.getScriptProperties();
    let from = Number(kept.getProperty('readTo')) || new Date(FIRST_DAY + 'T00:00:00+05:45').getTime();
    // A day at a time, so a long wait is caught up in pieces.
    while (Date.now() - began < LONGEST_RUN) {
      const to = Math.min(from + 24 * HOUR, began);
      // Six hours again each time: a mail can show in Gmail later than its own time. Twice does no harm.
      const mails = find(from - 6 * HOUR, to);
      for (let i = 0; i === 0 || i < mails.length; i += BATCH) {
        send(mails.slice(i, i + BATCH), i + BATCH >= mails.length ? to : null);
      }
      kept.setProperty('readTo', String(to));
      from = to;
      if (to >= began) break;
    }
    if (STATEMENTS) statements();
  } finally {
    lock.releaseLock();
  }
}

function find(from, to) {
  const query = SEARCH + ' after:' + Math.floor(from / 1000) + ' before:' + Math.ceil(to / 1000 + 1);
  const found = [];
  for (let page = 0; ; page += 50) {
    const threads = GmailApp.search(query, page, 50);
    GmailApp.getMessagesForThreads(threads).forEach((messages) => messages.forEach((m) => {
      const at = m.getDate().getTime();
      if (at < from || at > to) return;
      if (!isFrom(m.getFrom()) || SUBJECTS.indexOf(tidy(m.getSubject())) < 0) return;
      found.push({ id: m.getId(), at: new Date(at).toISOString(), text: m.getPlainBody().slice(0, 3000) });
    }));
    if (threads.length < 50) return found;
  }
}

// The bank statements that came as an attachment. Accounting says which ones it has not read yet.
function statements() {
  const files = [];
  GmailApp.getMessagesForThreads(GmailApp.search(STATEMENTS, 0, 50)).forEach((messages) => messages.forEach((m) => {
    if (!isFrom(m.getFrom()) || tidy(m.getSubject()).indexOf('account statement') !== 0) return;
    m.getAttachments({ includeInlineImages: false }).forEach((a, i) => {
      if (/\.(pdf|xlsx?|csv)$/i.test(a.getName()) && a.getSize() < 10 * 1024 * 1024) files.push({ id: m.getId() + ':' + i, at: m.getDate(), subject: m.getSubject(), file: a });
    });
  }));
  if (files.length === 0) return;
  files.sort((a, b) => a.at - b.at);
  const want = post('/statements', { ids: files.map((f) => f.id) }).want;
  files.filter((f) => want.indexOf(f.id) >= 0).forEach((f) => post('/statements', {
    file: { id: f.id, at: f.at.toISOString(), name: f.file.getName(), subject: f.subject.slice(0, 255), data: Utilities.base64Encode(f.file.getBytes()) },
  }));
}

function isFrom(from) {
  const address = (from.match(/<([^<>]+)>\s*$/) || [null, from])[1];
  return address.trim().toLowerCase() === SENDER;
}

function tidy(subject) {
  return subject.replace(/[\s-]+/g, ' ').trim().toLowerCase();
}

function send(mails, readTo) {
  post('', { mails: mails, read_to: readTo === null ? null : new Date(readTo).toISOString() });
}

function post(path, body) {
  const answer = UrlFetchApp.fetch(ADDRESS + path, {
    method: 'post',
    contentType: 'application/json',
    headers: { Authorization: 'Bearer ' + KEY, Accept: 'application/json' },
    payload: JSON.stringify(body),
    muteHttpExceptions: true,
  });
  if (answer.getResponseCode() !== 200) {
    throw new Error('Packrs accounting answered ' + answer.getResponseCode() + '. It tries again in 15 minutes.');
  }
  return JSON.parse(answer.getContentText());
}
