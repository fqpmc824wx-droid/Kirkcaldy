// Synthetic import set for the acceptance run: 30 households (about 45 people) shaped like the
// prototype's ImportLead (CONTRACT §12.2.15). EVERYTHING HERE IS INVENTED:
//   - surnames are obviously fictional ("Testwood", "Placeholder", "Specimen" ...)
//   - mobiles are Ofcom drama numbers 07700 900100–900199, the landline is Ofcom's 01632 960xxx
//   - emails are @example.test, addresses are "Example Road" and similar
// Nothing here is, or is derived from, a real patient.
'use strict';

const SUN = '2026-11-15';
const iso = (d, t) => `${d}T${t}:00.000Z`; // November: London = UTC

/** role keys the acceptance spec refers to → household index (1-based). */
const ROLE = {
  family: 1,        // Got details with family (item 4), stays complete for Claude's Dentally round trip
  noAnswer: 2,      // 1 No answer (attempt 3 → E1, never a text) + Undo
  voicemail: 3,     // 2 Voicemail + Undo
  callback: 4,      // 3 Call back + Undo
  wrong: 5,         // 5 Wrong number + Undo
  notInterested: 6, // 6 Not interested + Undo
  prefers: 7,       // M Prefers messages + Undo
  skip: 8,          // → Skip + Undo
  askHamza: 9,      // @ Ask Hamza + Undo
  stop: 10,         // X They said stop (Undo refused; owner-only undo)
  cbDue: 11,        // imported call-back Mon 09:30 (T1)
  cbLater: 12,      // imported call-back Mon 14:30
  complete: 13,     // On the list, in Dentally
  lost: 14,         // Not going ahead
  landline: 15,     // landline: no WhatsApp, never texted
  wrongTag: 16,     // "Phone not working: use email"
  privateTag: 17,   // asked about private, Waiting for reply
  fresh: 18,        // New (signed up Sunday afternoon)
  finishThese: 19,  // dialled, nothing logged → Finish these
  mobile: 20,       // Amy's call on the clinic mobile (call-back booked from the outcome sheet)
  search: 21,       // search target (digits, postcode)
  boardGuard: 22,   // Board: On the list refused while something is missing
  detailsUndo: 23,  // single person: Got details → On the list → Undo
  otherPhone: 24,   // "Rang from another phone? → Yes, log it" (No answer without a dial here)
  familyOwed: 28,   // Got details with only the main person's DOB and first line: family still to name (2 on the form)
};

const FIRST = ['Morven', 'Callum', 'Isla', 'Euan', 'Fiona', 'Rory', 'Kirsty', 'Lewis', 'Ailsa', 'Duncan', 'Eilidh', 'Struan', 'Morag',
  'Gregor', 'Catriona', 'Hamish', 'Shona', 'Ewan', 'Iona', 'Fraser', 'Mhairi', 'Lachlan', 'Rhona', 'Alasdair', 'Kenna', 'Torquil',
  'Elspeth', 'Calum', 'Freya', 'Innes'];
const LAST = ['Testwood', 'Sampleton', 'Fixture', 'Mockridge', 'Dummett', 'Placeholder', 'Testwell', 'Specimen', 'Proforma', 'Templeman',
  'Sampleford', 'Exampleton', 'Testcase', 'Fakeham', 'Mockett', 'Stubbs', 'Dummyfield', 'Testerson', 'Samplewell', 'Mockford',
  'Fixtureby', 'Exampleby', 'Testmore', 'Stubfield', 'Placeby', 'Dummington', 'Mockley', 'Sampleby', 'Testhill', 'Fakewell'];
const STREETS = ['Example Road', 'Sample Street', 'Test Avenue', 'Fixture Lane', 'Mock Crescent', 'Placeholder Place'];
const SOURCES = ['facebook', 'facebook', 'instagram', 'website', 'leaflet', 'banner', 'facebook', 'fbgroups'];
const PC = ['KY1 1AA', 'KY1 2AB', 'KY1 3BD', 'KY2 5DE', 'KY2 6QQ', 'KY1 4EF', 'KY2 7GH', 'KY1 1JL'];

function household(i) {
  const first = FIRST[i - 1];
  const last = LAST[i - 1];
  const day = String(2 + ((i * 5) % 12)).padStart(2, '0'); // signed up 2–13 Nov
  const signed = iso(`2026-11-${day}`, `${String(8 + (i % 12)).padStart(2, '0')}:${String((i * 13) % 60).padStart(2, '0')}`);
  const mobile = `07700 900${String(100 + i)}`;
  const hasEmail = i % 3 !== 0 || [ROLE.noAnswer, ROLE.wrong, ROLE.prefers, ROLE.stop].includes(i);
  const email = hasEmail ? `${first.toLowerCase()}.${last.toLowerCase()}@example.test` : undefined;
  const people = [ROLE.family].includes(i) ? 3 : [ROLE.complete, 24, 27].includes(i) ? 2 : [ROLE.detailsUndo, ROLE.noAnswer].includes(i) ? 1 : 1 + (i % 3);
  const h = {
    ref: `proto-${String(i).padStart(3, '0')}`,
    name: `${first} ${last}`,
    phone: mobile,
    email,
    postcode: PC[i % PC.length],
    source: SOURCES[i % SOURCES.length],
    ad_name: SOURCES[i % SOURCES.length] === 'facebook' ? (i % 2 ? 'Ad A' : 'Ad B') : undefined,
    signed_up_at: signed,
    form_who_for: people > 1 ? 'family' : 'adult',
    form_people: people,
    stage: 'to call',
    attempts: 0,
    tags: [],
    first_email_sent_at: email ? signed.replace(/T(\d\d):/, (m, hh) => `T${String(Math.min(20, +hh + 1)).padStart(2, '0')}:`) : undefined,
    // "She already got the opener": the prototype texted every mobile at sign-up.
    text_sent_at: signed,
    consent: { source: 'import', at: signed },
    persons: [{ role: 'main', first_name: first, last_name: last }],
    activity: [
      { at: signed, actor: 'claude', kind: 'claude', text: 'Sign-up received' },
      ...(email ? [{ at: signed, actor: 'claude', kind: 'email', text: 'C1 sent' }] : []),
      { at: signed, actor: 'claude', kind: 'text', text: 'Text sent (prototype)' },
    ],
  };
  if (i % 4 === 0) h.owner_email = 'hamza@example.test';
  return h;
}

function build() {
  const out = [];
  for (let i = 1; i <= 30; i++) out.push(household(i));
  const H = (role) => out[ROLE[role] - 1];

  H('noAnswer').attempts = 2; // the next No answer is attempt 3 → E1 "We tried to ring" (never a text)
  H('noAnswer').activity.push(
    { at: '2026-11-12T10:05:00.000Z', actor: 'user:hamza@example.test', kind: 'call_out', outcome: 'no_answer' },
    { at: '2026-11-13T14:20:00.000Z', actor: 'user:hamza@example.test', kind: 'call_out', outcome: 'no_answer' },
  );
  H('family').background = 'Prototype note: three of them, mum and two others.';
  H('cbDue').stage = 'call back';
  H('cbDue').follow_up = { at: '2026-11-16T09:30:00.000Z', has_time: true };
  H('cbDue').activity.push({ at: '2026-11-13T11:00:00.000Z', actor: 'user:hamza@example.test', kind: 'call_out', outcome: 'callback', text: 'ring Monday morning' });
  H('cbLater').stage = 'call back';
  H('cbLater').follow_up = { at: '2026-11-16T14:30:00.000Z', has_time: true };

  const c = H('complete');
  c.stage = 'on the list';
  c.persons = [
    { role: 'main', first_name: 'Morag', last_name: 'Testcase', dob: '1979-03-21', address_line1: '7 Sample Street', postcode: 'KY1 2AB', dentally_patient_id: '900001' },
    { role: 'member', first_name: 'Iain', last_name: 'Testcase', dob: '2012-09-02', dentally_patient_id: '900002' },
  ];
  H('lost').stage = 'not going ahead';
  const ll = H('landline');
  ll.phone = '01632 960015';
  delete ll.text_sent_at; // a landline is never texted
  ll.activity = ll.activity.filter((a) => a.kind !== 'text');
  H('wrongTag').tags = ['Phone not working: use email'];
  H('privateTag').tags = ['Asked about private'];
  H('privateTag').stage = 'waiting for reply';
  H('privateTag').follow_up = { at: '2026-11-17T10:00:00.000Z', has_time: false };
  const f = H('fresh');
  f.stage = 'new';
  f.signed_up_at = iso(SUN, '16:30');
  f.text_sent_at = iso(SUN, '16:31');
  f.consent.at = f.signed_up_at;
  H('search').postcode = 'KY2 6QQ';
  // A couple of households already have a member named, with a DOB.
  out[23].persons.push({ role: 'member', first_name: 'Ruaridh', last_name: LAST[23], dob: '2016-04-11' });
  out[26].persons.push({ role: 'member', first_name: 'Kenzie', last_name: LAST[26] });
  out[28].persons[0].dob = '1990-07-19';
  out[28].persons[0].address_line1 = `${29} ${STREETS[29 % STREETS.length]}`;
  out[28].persons[0].pending = true; // waiting to go into Dentally → Claude's push_dentally
  // Some Waiting for reply rows, as the prototype had.
  for (const i of [25, 26, 30]) { out[i - 1].stage = 'waiting for reply'; out[i - 1].follow_up = { at: '2026-11-16T08:00:00.000Z', has_time: false }; }
  return out;
}

module.exports = { build, ROLE, LAST, FIRST };
