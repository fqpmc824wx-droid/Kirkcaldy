// A stateful mock of the staff API, shaped exactly like CONTRACT.md §5–§11, for the Playwright smoke run.
// Synthetic data only: invented names, Ofcom drama numbers (07700 900xxx, 01632 960xxx), .test emails.
// It enforces X-CSRF-Token on unsafe methods and answers ETag/304, so the real client code paths run.

const MIN = 60000, HOUR = 3600000, DAY = 86400000;

export function createMock(opts = {}) {
  const NOW = Date.parse(opts.now || '2026-11-16T09:20:00.000Z'); // Monday 09:20 London (GMT)
  const iso = (off = 0) => new Date(NOW + off).toISOString();
  const at = (dayOff, hhmm) => { const [h, m] = hhmm.split(':').map(Number); const d = new Date(NOW); d.setUTCHours(h, m, 0, 0); return new Date(d.getTime() + dayOff * DAY).toISOString(); };
  const id = (n) => `01JTEST${String(n).padStart(19, '0')}`;
  const AMY = { id: id(901), name: 'Amy', initials: 'A' };
  const HAMZA = { id: id(902), name: 'Hamza', initials: 'H' };
  const users = {
    'amy@example.test': { ...AMY, role: 'reception', email: 'amy@example.test', password: 'harbour-lantern-oats-71', totp: false },
    'hamza@example.test': { ...HAMZA, role: 'owner', email: 'hamza@example.test', password: 'tolbooth-lighthouse-kettle-29', totp: true },
    // A no-password one-tap-link caller (CONTRACT §2.2): she signs in only through /invite/devicetoken.
    'bea@example.test': { id: id(903), name: 'Bea', initials: 'B', role: 'reception', email: 'bea@example.test', password: null, totp: false, link: true },
  };
  const OWNER_PERMS = ['account.self', 'leads.read', 'leads.write', 'queue.claim', 'outcomes.log', 'sensitive.reveal', 'details.write', 'stop.set', 'flags.resolve_own', 'templates.read', 'team.view_own', 'settings.read', 'texts.send',
    'stop.undo', 'lock.break', 'flags.resolve_any', 'merge', 'bulk', 'lists.save', 'templates.edit', 'blocked_terms.manage', 'rules.manage', 'claude.pause', 'practice_mode.switch', 'money.view', 'team.view_all', 'audit.view', 'export', 'erase', 'users.manage', 'shifts.manage', 'settings.manage', 'api_tokens.manage', 'practice.reset', 'text.log_external', 'texts.override', 'meta.manage'];
  const RECEPTION_PERMS = OWNER_PERMS.slice(0, 13);

  const state = {
    texts: {},
    email: opts.signedInAs || null, sessionState: opts.signedInAs ? 'active' : null, csrf: 'a'.repeat(64),
    rulesAck: { 'amy@example.test': opts.amyAcked ? iso(-DAY) : null, 'hamza@example.test': iso(-2 * DAY) },
    practiceDismissed: {}, clinicDevice: null, idle: false, reauthUntil: 0, owner2fa: false,
    kind: opts.signedInAs === 'bea@example.test' ? 'device' : 'password', // the session kind (device = one-tap link)
    devices: [{ id: '7002', current: false, kind: 'device', device: 'Chrome on Windows', created_at: iso(-3 * DAY), last_active_at: iso(-2 * HOUR), last_seen_at: iso(-MIN), expires_at: iso(87 * DAY), ip: '127.0.0.1', is_clinic_device: null, is_handset: false },
      { id: '7001', current: false, kind: 'device', device: 'Safari on iPhone', created_at: iso(-5 * DAY), last_active_at: iso(-DAY), last_seen_at: iso(-DAY), expires_at: iso(85 * DAY), ip: '127.0.0.1', is_clinic_device: null, is_handset: false }],
    created: [],
    calling: { open: true, start: '08:00', end: '21:00', closes_at: at(0, '21:00'), opens_at: null, minutes_left: 700, warn: false },
    log: [], reveals: [], done: new Set(), snapshots: {}, seq: 100, csrfFailures: 0, etagHits: 0,
    targets: { target_patients_day: 15, target_complete_pct: 95, target_calls_day: 50, target_details_day: 20, goal_total: 1200, goal_date: '2027-01-31' }, targetPatches: [],
  };
  const TARGET_KEYS = ['target_patients_day', 'target_complete_pct', 'target_calls_day', 'target_details_day', 'goal_total', 'goal_date'];
  // Numbers v2 (design-mocks/08-numbers) from the owner's targets. Example figures: synthetic only.
  const numbersV2 = (range, money) => {
    const t = state.targets, days = { today: 1, week: 7, month: 30 }[range] ?? null;
    const st = (v, tg, close = 0.8) => (!tg ? 'none' : v >= tg ? 'on' : v >= tg * close ? 'close' : 'behind');
    const made = { today: 54, week: 310, month: 1100, all: 1450 }[range] || 54, details = { today: 19, week: 120, month: 400, all: 470 }[range] || 19;
    const ad = (key, name, source, ad_id, spend, signups, people, complete) => ({ key, name, source, ad_id, signups, people, complete,
      spend_pence: money ? spend : null, per_signup_pence: money && spend ? Math.floor(spend / signups) : null, per_complete_pence: money && spend && complete ? Math.floor(spend / complete) : null });
    return {
      range, date_label: 'Monday 16 November', example: true, money,
      targets: { patients_day: t.target_patients_day, complete_pct: t.target_complete_pct, calls_day: t.target_calls_day, details_day: t.target_details_day, goal_total: t.goal_total, goal_date: t.goal_date },
      kpis: [
        { key: 'patients', value: 482, today: 16, target: t.target_patients_day, status: st(16, t.target_patients_day) },
        { key: 'complete', value: 92, complete: 442, people: 482, target: t.target_complete_pct, to_target: t.target_complete_pct ? Math.max(0, Math.ceil(t.target_complete_pct * 482 / 100) - 442) : null, status: st(92, t.target_complete_pct, 0.9) },
        { key: 'family', value: 150, today: 5, per_family: 1.6, target: null, status: 'none' },
        { key: 'projected', value: t.goal_date ? 1250 : null, goal_date: t.goal_date, target: t.goal_total, pace_per_day: 14.3, status: t.goal_date ? st(1250, t.goal_total, 0.9) : 'none' },
      ],
      calls_range: { made, made_target: days && t.target_calls_day ? t.target_calls_day * days : null, made_status: days ? st(made, t.target_calls_day * days) : 'none', answered: Math.round(made * 0.61), answered_pct: 61, no_answer: made - Math.round(made * 0.61),
        details, details_target: days && t.target_details_day ? t.target_details_day * days : null, details_status: days ? st(details, t.target_details_day * days) : 'none', family: 11, by_caller: [{ name: 'Beth', n: Math.round(made * 0.85) }, { name: 'Amy', n: made - Math.round(made * 0.85) }] },
      daily_new: [9, 11, 8, 12, 13, 10, 13, 15, 12, 17, 14, 18, 15, 16].map((n, i) => ({ date: `2026-11-${String(3 + i).padStart(2, '0')}`, label: `${3 + i} Nov`, n })),
      ads: [ad('ad:d', 'Ad D "Over 400"', 'facebook', 'ad-d', 5200, 31, 47, 41), ad('ad:e', 'Ad E "Stop travelling"', 'facebook', 'ad-e', 700, 3, 4, 3),
        ad('src:leaflet', 'Leaflets', 'leaflet', null, null, 46, 71, 60), ad('src:website', 'Website', 'website', null, 0, 38, 55, 50)],
      dropouts: [{ key: 'no_dob_7d', label: 'No date of birth, 7+ days', n: 28, list: 'missing-dob' }, { key: 'not_reached_3', label: 'Not reached after 3 tries', n: 12, list: 'three-no-answers' },
        { key: 'stop_or_not', label: 'Said stop or not interested', n: 6, list: 'stopped' }, { key: 'wrong_no_email', label: 'Wrong number, no email', n: 3, list: 'wrong-number' }],
    };
  };

  // ------------------------------------------------------------ synthetic people
  const person = (n, o) => ({
    id: id(n), role: 'main', first_name: null, last_name: null, age: null, is_child: false, birth_year: null, dob_masked: null, has_dob: false,
    address_masked: null, has_address: false, postcode: null, needs: [], dentally: { status: 'not_yet', patient_id: null, error: null, synced_at: null, expected_at: null },
    details_source: null, confirmed_read_back: false, details_taken: null, version: 1, ...o,
  });
  const claudeInfo = (o = {}) => ({ first_email_sent_at: at(-3, '08:13'), text_sent_at: at(-3, '09:13'), text_skip: false, text_hold_until: null, text_state: 'used', text_label: 'Text: used Fri 4 Dec, 09:13', will: [], ...o });
  const lead = (n, o) => {
    const l = {
      id: id(n), name: '', first_name: '', initials: '', age: null, household_size: 1, family_badge: 0,
      phone: '07700 900100', phone_e164: '+447700900100', phone_type: 'mobile', phone_status: 'ok', postcode: 'KY1 2XX',
      stage: 'new', stage_days: 0, needs: [], dentally: [], next_step: null, owner: null, lock: null,
      stop: { all: false, call: false, whatsapp: false, email: false }, source: 'facebook', ad_name: 'Ad A', signed_up_at: at(-3, '08:12'),
      claude_will: null, tries: { today: 0, since_reached: 0, bands_tried: [] }, is_practice: false, version: 3,
      email: null, email_status: 'none', whatsapp_ok: true, preferred_channel: null, alt_contact: null,
      allowed: { call: true, whatsapp: true, email: false, reasons: { call: null, whatsapp: null, email: 'No email address' } },
      form: { people: 1, who_for: 'adult', registered_elsewhere: 'not_sure' }, family_closed: false, placeholders: 0, household_complete: false,
      consent: { source: 'meta_form', at: at(-3, '08:12'), text_version: 'v1', marketing_opt_in: false },
      attempts: { total: 0, today: 0, since_reached: 0, bands_tried: [], voicemail_left_at: null, reached_at: null, try_next: null },
      contact: { last_at: null, last_channel: null, last_by: null, cooloff_until: null },
      claude: claudeInfo(), stop_detail: null, lost: null, tags: [], background_notes: null, duplicates: [],
      told_us: { lines: [], updated_at: null, updated_by: null, stale: true }, tracker_checks: [], hold: false, hold_detail: null,
      sign_up: { at: at(-3, '08:12'), source: 'facebook', ad_name: 'Ad A' }, ...o,
    };
    l.first_name = l.first_name || l.name.split(' ')[0];
    l.initials = l.name.split(' ').map((x) => x[0] + '.').join('');
    l.sign_up = { at: l.signed_up_at, source: l.source, ad_name: l.ad_name };
    return l;
  };
  const leads = [
    lead(1, { name: 'Morag Baird', age: 41, household_size: 3, family_badge: 2, phone: '07700 900123', phone_e164: '+447700900123', stage: 'callback', stage_days: 1,
      email: 'm.baird@example.test', email_status: 'ok', allowed: { call: true, whatsapp: true, email: true, reasons: { call: null, whatsapp: null, email: null } },
      ad_name: 'Ad B', form: { people: 3, who_for: 'family', registered_elsewhere: 'not_sure' }, placeholders: 1,
      next_step: { type: 'callback', at: at(0, '09:30'), band: null, note: null, said: 'ring after the school run', assigned_to: AMY, booked_by: AMY, status: 'soon', label: 'Call-back Mon 09:30' },
      tries: { today: 0, since_reached: 1, bands_tried: ['B'] }, attempts: { total: 1, today: 0, since_reached: 1, bands_tried: ['B'], voicemail_left_at: null, reached_at: null, try_next: 'evening' },
      owner: AMY, tags: [{ key: 'asked_private', label: 'Asked about private' }], background_notes: 'From the old tracker: prefers mornings. Two children at the primary school.',
      best_time: 'Call-back 09:30', other_practice: 'Also a patient at Example Dental House',
      told_us: { lines: [{ channel: 'whatsapp', label: 'WhatsApp', text: 'Waiting on us · 26 Nov from her | Gave: Sent her address | Asked: When do you open? | Said: Will send the kids\' names later', updated_at: at(-3, '10:00'), updated_by: { type: 'claude', name: 'Claude', user_id: null } }],
        updated_at: at(-3, '10:00'), updated_by: { type: 'claude', name: 'Claude', user_id: null }, stale: true },
      tracker_checks: ['CONFIRM NAME (could be Morag Bairdson)'],
      // V1.2 E2, E3, E5
      open_questions: [{ id: id(5090), at: at(-2, '15:12'), text: 'Can my mum join too?', from: 'Reply by email', ask_hamza: false }],
      form_answers: { fields: [{ label: 'Who it is for', value: 'Me and my two kids' }, { label: 'How many people', value: '3' }, { label: 'Names', value: 'Morag, Rory and Ella' }], people: 3 },
      family_slots: ['Daughter, 6'] }),
    lead(2, { name: 'Ewan Keddie', phone: '07700 900456', phone_e164: '+447700900456', signed_up_at: iso(-6 * MIN), ad_name: 'Ad A',
      claude: claudeInfo({ text_sent_at: null, first_email_sent_at: iso(-5 * MIN), text_state: 'held', text_hold_until: iso(54 * MIN), text_label: 'Text: held until 10:14' }) }),
    lead(3, { name: 'Fiona Lumsden', age: 37, household_size: 2, family_badge: 1, phone: '07700 900789', phone_e164: '+447700900789', stage: 'complete', stage_days: 2, source: 'website', ad_name: null,
      form: { people: 2, who_for: 'family', registered_elsewhere: 'no' }, household_complete: true, family_closed: true, dentally: ['in_dentally', 'in_dentally'], owner: AMY,
      claude: claudeInfo({ text_skip: true, text_sent_at: null, text_state: 'skipped', text_label: 'Text: not needed (details complete)' }) }),
    lead(4, { name: 'Isla Wishart', age: 52, phone: '07700 900321', phone_e164: '+447700900321', stage: 'awaiting', stage_days: 4,
      lock: { user: HAMZA, since: iso(-2 * MIN), mine: false }, claude_will: { text: 'Claude will email her at about 15:05', at: at(0, '15:05') },
      claude: claudeInfo({ will: [{ action: 'send_email', template_key: 'E1', at: at(0, '15:05'), label: 'Claude will email her at about 15:05 ("We tried to ring")' }] }) }),
    lead(5, { name: 'Shona Reid', age: 35, phone: '07700 9•••••', phone_e164: undefined, stage: 'lost', stage_days: 1,
      stop: { all: true, call: false, whatsapp: false, email: false }, allowed: { call: false, whatsapp: false, email: false, reasons: { call: 'Stop is on', whatsapp: 'Stop is on', email: 'Stop is on' } },
      stop_detail: { channels: ['all'], reason: 'asked us not to ring', how: 'phone', by: { type: 'user', name: 'Amy', user_id: AMY.id }, at: at(-1, '11:02') },
      lost: { reason: 'has_dentist', note: null, at: at(-1, '11:02') }, dentally: ['in_dentally'] }),
    lead(6, { name: 'Callum Rennie', age: 29, phone: '07700 900654', phone_e164: '+447700900654', stage: 'callback', stage_days: 0,
      next_step: { type: 'callback', at: at(0, '17:30'), band: null, note: null, said: 'after work', assigned_to: HAMZA, booked_by: AMY, status: 'later', label: 'Call-back Mon 17:30' } }),
    lead(7, { name: 'Derek Moffat', age: 63, phone: '01632 960123', phone_e164: '+441632960123', phone_type: 'landline', stage: 'tocall', stage_days: 3, source: 'leaflet', ad_name: null,
      allowed: { call: true, whatsapp: false, email: false, reasons: { call: null, whatsapp: 'Landline: no WhatsApp', email: 'No email address' } },
      tries: { today: 0, since_reached: 2, bands_tried: ['A', 'B'] }, claude: claudeInfo({ text_sent_at: null, text_state: 'not_applicable', text_label: 'Text: not for landlines' }),
      next_step: { type: 'ring', at: at(-1, '17:00'), band: 'C', note: null, said: null, assigned_to: null, booked_by: null, status: 'late', label: 'Ring · overdue since Sat' } }),
    lead(8, { name: 'Practice Patient', phone: '07700 900000', phone_e164: '+447700900000', is_practice: true, source: 'other', ad_name: null, form: { people: 2, who_for: 'family', registered_elsewhere: 'no' }, placeholders: 1 }),
  ];
  const persons = {
    [id(1)]: [person(11, { first_name: 'Morag', last_name: 'Baird', age: 41, postcode: 'KY1 2XX', needs: ['dob', 'address'] }),
      person(12, { role: 'member', first_name: 'Rory', last_name: 'Baird', age: 11, is_child: true, birth_year: 2015, has_dob: true, dob_masked: '••/••/2015',
        dentally: { status: 'pending', patient_id: null, error: null, synced_at: null, expected_at: at(0, '10:05') }, details_source: 'call', confirmed_read_back: true, details_taken: { by: AMY, at: at(-2, '15:12') } })],
    [id(2)]: [person(21, { first_name: 'Ewan', last_name: 'Keddie', postcode: 'KY1 2XX', needs: ['dob', 'address'] })],
    [id(3)]: [person(31, { first_name: 'Fiona', last_name: 'Lumsden', age: 37, has_dob: true, dob_masked: '••/••/1989', birth_year: 1989, has_address: true, address_masked: '•• Sample Street', postcode: 'KY2 5XX', dentally: { status: 'in_dentally', patient_id: '51234', error: null, synced_at: at(-1, '10:05'), expected_at: null, url: 'https://app.dentally.co/patients/51234' } }),
      person(32, { role: 'member', first_name: 'Ollie', last_name: 'Lumsden', age: 9, is_child: true, birth_year: 2017, has_dob: true, dob_masked: '••/••/2017', dentally: { status: 'in_dentally', patient_id: '51235', error: null, synced_at: at(-1, '10:05'), expected_at: null } })],
    [id(4)]: [person(41, { first_name: 'Isla', last_name: 'Wishart', age: 52, has_dob: true, dob_masked: '••/••/1974', needs: ['address'], dentally: { status: 'error', patient_id: null, error: 'possible duplicate in Dentally', synced_at: null, expected_at: null } })],
    [id(5)]: [person(51, { first_name: 'Shona', last_name: 'Reid', age: 35, has_dob: true, dob_masked: '••/••/1991', has_address: true, address_masked: '•• Example Road', dentally: { status: 'in_dentally', patient_id: '51240', error: null, synced_at: null, expected_at: null } })],
    [id(6)]: [person(61, { first_name: 'Callum', last_name: 'Rennie', age: 29, has_dob: true, dob_masked: '••/••/1997', needs: ['address'] })],
    [id(7)]: [person(71, { first_name: 'Derek', last_name: 'Moffat', age: 63, has_dob: true, dob_masked: '••/••/1963', needs: ['address'] })],
    [id(8)]: [person(81, { first_name: 'Practice', last_name: 'Patient', needs: ['dob', 'address'] })],
  };
  const actor = (u) => ({ type: 'user', name: u.name, user_id: u.id });
  const CLAUDE = { type: 'claude', name: 'Claude', user_id: null };
  const act = (n, o) => ({ id: id(5000 + n), at: iso(), actor: CLAUDE, kind: 'claude', outcome: null, band: null, template_key: null, number_used: null, text: null, label: '', claude: false, undone: false, undo_until: null, meta: {}, ...o });
  const history = {};
  for (const l of leads) history[l.id] = [act(l.id.slice(-3) * 10, { at: l.signed_up_at, actor: { type: 'patient', name: 'Facebook form', user_id: null }, kind: 'system', label: `Signed up · ${l.form.people} ${l.form.people === 1 ? 'person' : 'people'} · ${l.form.who_for === 'family' ? 'Family' : 'Adult'}` })];
  history[id(1)].unshift(
    act(11, { at: at(-2, '15:10'), actor: actor(AMY), kind: 'call_out', outcome: 'no_answer', band: 'B', label: 'Call · no answer (pm) · 1 min' }),
    act(12, { at: at(-3, '09:13'), kind: 'text', label: 'Text sent (the one text)', claude: true }),
    act(13, { at: at(-3, '08:13'), kind: 'email', template_key: 'C1', label: 'Email "details request" sent', claude: true }),
    act(14, { at: at(-2, '15:12'), actor: actor(AMY), kind: 'reply', label: 'Email reply', text: 'Rory is 11, his birthday is in May. Ring me after the school run.', claude: false }),
    // V1.2 E1: an old tracker note the server sends to the owner only (marked old_tracker).
    act(15, { at: at(-4, '09:00'), actor: { type: 'system', name: 'System', user_id: null }, kind: 'note', label: 'Note', text: 'Old tracker: wording reception never sees', old_tracker: true }),
  );
  history[id(2)].unshift(act(21, { at: iso(-5 * MIN), kind: 'email', template_key: 'C1', label: 'Email "details request" sent', claude: true }));

  const flags = [
    { id: id(701), kind: 'missed_callback', lead: { id: id(6), name: 'Callum Rennie', initials: 'C.R.' }, person_id: null, created_at: iso(-20 * MIN), created_by: { type: 'system', name: 'System', user_id: null },
      text: 'Missed call-back · C.R. 08:45 · Amy', suggested: { kind: 'callback', at: at(0, '17:30') }, assignee: 'owner',
      actions: [{ key: 'ring_now', label: 'Ring now', primary: true }, { key: 'rebook', label: 'Rebook' }, { key: 'give_to_me', label: 'Give to me' }], resolved_at: null, version: 1 },
    { id: id(702), kind: 'ask_hamza', lead: { id: id(4), name: 'Isla Wishart', initials: 'I.W.' }, person_id: null, created_at: iso(-40 * MIN), created_by: actor(AMY),
      text: 'Amy asks: "can her mum in a care home join?" · I.W.', suggested: null, assignee: 'owner', actions: [{ key: 'open', label: 'Open' }, { key: 'done', label: 'Reply to Amy' }], resolved_at: null, version: 1 },
    { id: id(703), kind: 'dentally_error', lead: { id: id(4), name: 'Isla Wishart', initials: 'I.W.' }, person_id: id(41), created_at: iso(-HOUR), created_by: CLAUDE,
      text: 'Dentally error · I.W.: possible duplicate in Dentally', suggested: null, assignee: 'anyone', actions: [{ key: 'open', label: 'Fix' }], resolved_at: null, version: 1 },
    { id: id(704), kind: 'reply_to_check', lead: { id: id(1), name: 'Morag Baird', initials: 'M.B.' }, person_id: null, created_at: iso(-30 * MIN), created_by: CLAUDE,
      text: 'Morag Baird · email reply · 08:50 · "Can you ring me after 5? I\'m at work." · Claude read this as: wants a call-back after 17:00', suggested: { kind: 'callback', at: at(0, '17:15') }, assignee: 'anyone',
      actions: [{ key: 'rebook', label: 'Book call-back 17:15', primary: true }, { key: 'open', label: 'Open Morag' }, { key: 'done', label: 'Done, nothing needed' }], resolved_at: null, version: 1 },
  ];

  // ------------------------------------------------------------ helpers
  const me = () => users[state.email];
  if (opts.newDevice) flags.push({ id: id(705), kind: 'new_device', lead: null, person_id: null, created_at: iso(-5 * MIN), created_by: actor(AMY),
    text: 'Bea signed in on a new device: Safari on iPhone, Mon 16 Nov 09:15. Not expected? Team & logins › Devices › Sign out.',
    suggested: { kind: 'devices', user_id: id(903), name: 'Bea' }, assignee: 'owner', actions: [{ key: 'devices', label: 'See devices', primary: true }, { key: 'done', label: 'Done' }], resolved_at: null, version: 1 });
  const findLead = (lid) => leads.find((l) => l.id === lid);
  const recompute = (l) => {
    const ps = persons[l.id] || [];
    const needs = [];
    for (const p of ps) {
      if (!p.has_dob) needs.push({ person_id: p.id, first_name: p.first_name, need: 'dob' });
      if (p.role === 'main' && !p.has_address) needs.push({ person_id: p.id, first_name: p.first_name, need: 'address' });
      p.needs = [...(!p.has_dob ? ['dob'] : []), ...(p.role === 'main' && !p.has_address ? ['address'] : [])];
    }
    l.placeholders = l.family_closed ? 0 : Math.max(0, (l.form.people || 1) - ps.length);
    if (l.placeholders) needs.push({ person_id: null, first_name: null, need: 'family', count: l.placeholders });
    l.needs = needs;
    l.household_size = Math.max(ps.length, l.form.people || 1);
    l.family_badge = Math.max(0, ps.length - 1);
    l.dentally = ps.filter((p) => p.has_dob).map((p) => p.dentally.status);
    l.household_complete = needs.length === 0;
    const main = ps.find((p) => p.role === 'main');
    l.age = main?.age ?? l.age;
  };
  leads.forEach(recompute);
  const banners = (l) => {
    if (l.stop.all) return [{ kind: 'stop', text: 'Asked by phone · Sun 15 Nov 11:02 · Amy · "asked us not to ring"' }];
    const b = [];
    if (l.lock && !l.lock.mine) b.push({ kind: 'lock', text: `${l.lock.user.name} is on a call with ${l.first_name} (2 min). Wait, or ask ${l.lock.user.name} first.` });
    if (l.phone_status === 'wrong') b.push({ kind: 'wrong_number', text: `Wrong number. Call and WhatsApp are off for ${l.phone}. Claude has emailed for the right number.` });
    if (l.claude_will) b.push({ kind: 'claude_will', text: `◆ ${l.claude_will.text} ("We tried to ring").`.replace('◆ ', '') });
    return b.slice(0, 2);
  };
  // Staff texts (CONTRACT §9.22): the prototype's templates; Claude sends them through Dentally 08:00–21:00.
  const TXT = [['X1', 'Ask for date of birth and address', 'Hi {f}, thanks for joining the Kirkcaldy Dental & Implant Clinic waiting list! Please reply with your date of birth and the first line of your address.'],
    ['X2', 'Reminder', 'Hi {f}, reminder from Kirkcaldy Dental & Implant Clinic: please reply with your date of birth and first line of address for our waiting list.'],
    ['X3', 'Address only', "Hi {f}, it's Kirkcaldy Dental & Implant Clinic. To finish your waiting list details, please reply with the first line of your address."],
    ['X4', 'House or street number', "Hi {f}, it's Kirkcaldy Dental & Implant Clinic. Thanks for your details! Please reply with your house number and street name."],
    ['X5', 'Family names', "Hi {f}, it's Kirkcaldy Dental & Implant Clinic. Please reply with the name and date of birth of each family member you'd like on our waiting list."],
    ['X6', 'Write my own', "Hi {f}, it's Kirkcaldy Dental & Implant Clinic. "]];
  const textsOf = (l) => {
    const items = state.texts[l.id] || [];
    const sent = items.filter((x) => x.status === 'sent').length, waiting = items.filter((x) => x.status === 'waiting').length;
    const blocked = l.stop.all ? { code: 'stop_on', text: 'They said stop, so no texts.' }
      : l.phone_type === 'landline' ? { code: 'landline', text: "That's a landline: it can't get texts." }
      : l.phone_status === 'wrong' ? { code: 'wrong_number', text: 'Wrong number, so no texts. Add the right number first.' }
      : l.not_in_dentally ? { code: 'not_in_dentally', text: 'Text opens once their details are in Dentally (✓ Complete).' }
      : state.textsClosed ? { code: 'outside_hours', text: 'Texts only go 08:00–21:00 (Sundays from 11:00). Text opens at 08:00.' } // V1.2 D6
      : waiting ? { code: 'already_waiting', text: 'A text is already waiting to go to them. Cancel it first if you want to change it.' }
      : sent + waiting >= 3 ? { code: 'cap_reached', text: `${sent + waiting} texts already sent. Texts cost money: only Hamza can send another.` } : null;
    const can_override = blocked?.code === 'cap_reached' && users[state.email]?.role === 'owner';
    return { allowed: !blocked || can_override, blocked, can_override, practice: !!l.is_practice, cap: 3, sent, waiting, window: { open: state.calling.open, start: '08:00', end: '21:00' }, paused: false,
      templates: !blocked || can_override ? TXT.map(([key, name, body]) => ({ key, name, body: body.replace('{f}', l.first_name) })) : [], items: [...items].reverse() };
  };
  const detail = (l) => ({ lead: { ...l, texts: textsOf(l) }, persons: persons[l.id] || [], flags: flags.filter((f) => f.lead?.id === l.id), banners: banners(l),
    history: (history[l.id] || []).filter((a) => !a.old_tracker || me()?.role === 'owner'), history_next: null });
  const WHY = { [id(1)]: { tier: 'T1', text: 'Call-back she asked for, 09:30 ("ring after the school run", Amy, Sat)', late: false },
    [id(2)]: { tier: 'T2', text: 'Signed up 6 min ago', late: false }, [id(7)]: { tier: 'T4', text: 'Evening not tried yet · overdue since Sat', late: false },
    [id(4)]: { tier: 'T4', text: 'No reply since Thu', late: false }, [id(6)]: { tier: 'T1', text: 'Call-back 17:30', late: false }, [id(8)]: { tier: 'T4', text: 'Practice: a pretend person', late: false } };
  const queueOrder = [id(1), id(2), id(7), id(4)];
  const eligible = () => queueOrder.map(findLead).filter((l) => !state.done.has(l.id) && !l.stop.all && !l.stop.call && l.phone_status !== 'wrong' && l.stage !== 'lost' && l.stage !== 'complete' && !l.hold);
  const SCRIPT = (l) => {
    const first = l?.first_name || '{first}';
    const meName = me()?.name || 'Amy';
    const fam = l && (l.form.people || 1) > 1;
    return {
      sections: [
        { key: 'S1', title: 'Hello', text: `Hi, is that ${first}? It's ${meName} from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street. You joined our waiting list, so I'm just ringing to take a couple of details. Is now a good time?` },
        { key: 'S2', title: 'What we need', text: 'Could I take your date of birth, and the first line of your address?' },
        { key: 'S3', title: 'Family', text: "And you mentioned your family too. Who else would you like added? I just need each person's full name and date of birth." },
        { key: 'S4', title: 'Read back', text: `So that's ${first} {last}, born the {dob_words}, at {line1}, {postcode}… Is that all right?` }, // placeholders as the server leaves them (0002 S4)
        { key: 'S5', title: 'Closing', text: `Lovely, that's you all set. You're on our waiting list and we'll be in touch as soon as we open. Thanks, ${first}!` },
      ],
      show_family: !!fam,
      voicemail: { key: 'V1', allowed: true, left_at: null, text: `Hi ${first}, it's ${meName} from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street. Nothing to worry about, it's about the waiting list you joined. I'll send you a quick WhatsApp, or you can ring us back on 01592 214225. Thanks!` },
      answers: [
        { key: 'Q_NHS', chip: 'Is it NHS?', text: "We'll share all the details about that before we open, and everyone on the waiting list will be the first to know." },
        { key: 'Q_PRIVATE', chip: 'Private?', text: "Yes, we'll offer private treatment as well. I'll make a note that you're interested." },
        { key: 'Q_OPEN', chip: 'When do you open?', text: "We're opening soon. Everyone on the waiting list hears from us as soon as appointments are available." },
        { key: 'Q_WHERE', chip: 'Where are you?', text: "We're at 23–25 Tolbooth Street in Kirkcaldy, KY1 1RW." },
        { key: 'Q_REGISTER', chip: 'Does this register me?', text: "It puts you on our waiting list. When we open, we'll be in touch to book you in." },
        { key: 'Q_FAMILY', chip: 'Can my family join?', text: "Yes, adults, children and families can all join. I just need each person's name and date of birth." },
        { key: 'Q_LEAVE', chip: 'Do I need to leave my dentist?', text: "No, you don't need to do anything just now. Joining our waiting list doesn't change anything with your current dentist." },
        { key: 'Q_NUMBER', chip: 'How did you get my number?', text: "You filled in our waiting list form on Facebook and asked us to get in touch about it. If you'd rather we didn't, that's absolutely fine." },
        { key: 'Q_OTHER', chip: 'Something else', text: "That's a good question. I'll check and get back to you, so you get the right answer." },
        { key: 'Q_DELETE', chip: 'Delete my details', text: "No problem at all. I'll pass that to our practice manager, who'll sort it for you." },
      ],
      never_say: "No opening date or month · No other practice or group · Private only if they ask · Never 'text us' · No prices · Never 'NHS' · Never 'first come, first served', 'limited places', 'taking on / accepting / registering patients' · Never 'get you registered'",
    };
  };
  const quick = () => [
    { label: 'Later today 17:30', at: at(0, '17:30'), assignee: HAMZA, note: '17:30 is after your shift, so it goes to Hamza.' },
    { label: 'This evening 18:00', at: at(0, '18:00'), assignee: HAMZA },
    { label: 'Tomorrow morning', at: at(1, '09:30'), assignee: AMY },
    { label: 'Tomorrow after work', at: at(1, '17:15'), assignee: HAMZA },
  ];
  /** The family call (Anyone else in the family? tab): the S1F Hello with the names they gave, then the close. */
  const familyScript = (l) => {
    const sc = SCRIPT(l);
    const names = (persons[l.id] || []).filter((p) => p.role === 'member' && p.first_name).map((p) => p.first_name);
    const fam = names.length ? (names.length === 1 ? names[0] : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`) : 'your family';
    return { ...sc, variant: 'anyone_else', show_family: false, sections: [
      { key: 'S1F', title: 'Hello (anyone else?)', text: `Hi, is that ${l.first_name}? It's ${me()?.name || 'Amy'} from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street. You joined our waiting list with ${fam} - thanks! I'm just ringing to check: is there anyone else at home who'd like to join too?` },
      sc.sections[4]] };
  };
  // Never asked about family (0023): the server puts S3N after What we need, in place of S3.
  const neverAsked = (sc, l, cat) => ((cat === 'never_asked' || (l.household_size || 1) <= 1) && !l.family_asked && !l.family_closed
    ? { ...sc, sections: sc.sections.filter((x) => x.key !== 'S3').flatMap((x) => x.key === 'S2' ? [x, { key: 'S3N', title: 'Family', text: "And is there anyone else at home who'd like to join the waiting list too? If so, I just need each person's full name and date of birth." }] : [x]) } : sc);
  const card = (l, position = 1, cat = 'all') => ({
    lead: l, persons: persons[l.id] || [], why_now: WHY[l.id] || { tier: 'T4', text: 'Due today', late: false },
    lock: { token: 'lock-' + l.id, expires_at: iso(3 * MIN) }, position, total: eligible().length || 1,
    history: (history[l.id] || []).filter((a) => !a.old_tracker).slice(0, 5), script: cat === 'anyone_else' ? familyScript(l) : neverAsked(SCRIPT(l), l, cat), callback_options: quick(),
    offer_after: { no_answer: l.allowed.whatsapp ? 'W1' : null, voicemail: l.allowed.whatsapp ? 'W1' : null }, practice: l.is_practice,
  });
  const TEMPLATES = (l) => {
    const first = l?.first_name || '{first}';
    const meName = me()?.name || 'Amy';
    const t = [
      ['W1', 'whatsapp', 'Missed you', null, `Hi ${first}, it's ${meName} from Kirkcaldy Dental & Implant Clinic. I just tried to ring about the waiting list you joined. To finish your place I only need your date of birth and the first line of your address. Just reply here whenever suits. Thank you!`],
      ['W2', 'whatsapp', 'Family names', null, `Hi ${first}, it's ${meName} from Kirkcaldy Dental & Implant Clinic. Thanks for joining our waiting list. You mentioned your family too. Could you send me each person's full name and date of birth? Then they're on the list with you.`],
      ['W3', 'whatsapp', 'Call-back set', null, `Hi ${first}, it's ${meName} from Kirkcaldy Dental & Implant Clinic. As we said, I'll ring you today at 17:30. Speak then!`],
      ['W4', 'whatsapp', 'All done', null, `Thanks ${first}, that's everything we need. You're on our waiting list and we'll be in touch as soon as we open.`],
      ['W5', 'whatsapp', 'Details by message', null, `Hi ${first}, it's ${meName} from Kirkcaldy Dental & Implant Clinic, as we just said on the phone. Could you reply with your date of birth and the first line of your address? Thank you!`],
      ['W6', 'whatsapp', 'Your question', null, `Hi ${first}, it's ${meName} from Kirkcaldy Dental & Implant Clinic. Thanks for your message. {approved_answer} Any other questions, just reply here.`],
      ['E1', 'email', 'We tried to ring', 'Your place on our waiting list', `Hi ${first},\n\nWe've tried to give you a ring about your place on the waiting list at Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street.\n\nTo finish your place, we just need your date of birth and the first line of your address. Just reply to this email.\n\nKind regards,\nKirkcaldy Dental & Implant Clinic`],
      ['E2', 'email', 'Wrong number', 'Your waiting list sign-up: best number to reach you', `Hi ${first},\n\nWe tried to ring the number on your waiting list form for Kirkcaldy Dental & Implant Clinic, but it doesn't seem to connect. Could you reply with the best number to reach you, plus your date of birth and the first line of your address?\n\nKind regards,\nKirkcaldy Dental & Implant Clinic`],
      ['E3', 'email', 'Family names', 'Adding your family to our waiting list', `Hi ${first},\n\nThanks for joining the waiting list at Kirkcaldy Dental & Implant Clinic. You mentioned your family too. Could you reply with each person's full name and date of birth? Then they're on the list with you.\n\nKind regards,\n${meName}, Kirkcaldy Dental & Implant Clinic`],
    ];
    const sc = SCRIPT(null);
    for (const x of sc.sections) t.push([x.key, 'script', x.title, null, x.text.replace('Amy', '{me}')]);
    t.push(['V1', 'voicemail', 'Voicemail (mobile)', null, sc.voicemail.text]);
    for (const a of sc.answers) t.push([a.key, 'answer', a.chip, null, a.text]);
    return t.map(([key, channel, name, subject, body]) => ({ key, channel, name, use: null, subject, body, rendered: l ? { subject, body } : null, status: 'approved', approved_at: iso(-DAY), version: 1 }));
  };
  const LISTS = () => [
    ['ring-today', 'Ring today', eligible().length], ['callbacks-today', 'Call-backs today', 2], ['missing-dob', 'Missing date of birth', leads.filter((l) => l.needs.some((n) => n.need === 'dob')).length],
    ['family-to-get', 'Family names to get', leads.filter((l) => l.placeholders > 0).length], ['three-no-answers', '3+ no answers', 0], ['wrong-number', 'Wrong number', leads.filter((l) => l.phone_status === 'wrong').length],
    ['replies', 'Replies to check', 1], ['stuck', 'Stuck 3+ days', 2], ['dentally-errors', 'Dentally errors', 1], ['going-in', '✓ Saved', 1],
    ['not-reached', 'Not reached (owner decides)', 0], ['cant-reach', "Can't reach", 0], ['duplicates', 'Possible duplicates', 0], ['asked-private', 'Asked about private', 1, true],
    ['stopped', 'Stopped', leads.filter((l) => l.stop.all).length], ['not-going-ahead', 'Not going ahead', leads.filter((l) => l.stage === 'lost').length], ['finish-these', 'Finish these', 0],
  ].map(([key, label, count, owner_only]) => ({ key, label, count, owner_only: !!owner_only }));
  const visibleLeads = () => leads.filter((l) => !l.is_practice);

  const problem = (status, code, detail, extra = {}) => ({ status, body: { type: `https://team.kirkcaldydental.co.uk/problems/${code}`, title: code, status, code, detail, ...extra }, problem: true });
  const ok = (body, status = 200) => ({ status, body });
  const valid = (s) => { const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || ''); if (!m) return false; const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])); return d.getUTCDate() === +m[3] && d.getTime() <= NOW; };
  const applyDetails = (l, save) => {
    const fields = {};
    save.persons.forEach((p, i) => { if (p.dob && !valid(p.dob)) fields[`persons.${i}.dob`] = "That date doesn't exist."; });
    if (Object.keys(fields).length) return problem(400, 'validation_failed', 'Check the highlighted boxes.', { fields });
    const ps = persons[l.id] = persons[l.id] || [];
    for (const p of save.persons) {
      let t = p.id ? ps.find((x) => x.id === p.id) : null;
      if (!t) { t = person(++state.seq, { role: p.role, postcode: l.postcode }); ps.push(t); }
      if (p.first_name) t.first_name = p.first_name;
      if (p.last_name) t.last_name = p.last_name;
      if (p.dob) { const y = +p.dob.slice(0, 4); t.has_dob = true; t.birth_year = y; t.dob_masked = `••/••/${y}`; t.age = 2026 - y - (p.dob.slice(5) > '11-16' ? 1 : 0); t.is_child = t.age < 16; t._dob = p.dob; }
      if (p.address_line1) { t.has_address = true; t.address_masked = '•• ' + p.address_line1.replace(/^\S+\s/, ''); t._line1 = p.address_line1; }
      t.dentally = { status: 'pending', patient_id: null, error: null, synced_at: null, expected_at: at(0, '10:05') };
      t.confirmed_read_back = !!save.confirmed_read_back;
      t.details_taken = { by: AMY, at: iso() };
    }
    if (save.family_closed) l.family_closed = true;
    recompute(l);
    if (l.household_complete) { l.stage = 'complete'; l.next_step = null; }
    if (l.claude.text_state === 'held') { l.claude.text_skip = true; l.claude.text_state = 'skipped'; l.claude.text_label = 'Text: not needed (details taken)'; }
    l.version++;
    return null;
  };
  const snapshot = (l) => JSON.parse(JSON.stringify({ l, p: persons[l.id] }));
  const addHistory = (l, o) => { const a = act(++state.seq, { at: iso(), actor: actor(me()), ...o }); history[l.id] = [a, ...(history[l.id] || [])]; return a; };

  // ------------------------------------------------------------ the router
  function route(method, path, q, body, headers) {
    const u = me();
    if (path === '/api/health') return ok({ ok: true, version: 'mock', installed: true, time: iso() });
    // auth
    if (path === '/api/auth/login' && method === 'POST') {
      const usr = users[(body.email || '').toLowerCase()];
      if (!usr || usr.password !== body.password) return problem(401, 'bad_credentials', 'Email or password not right.');
      state.email = usr.email; state.sessionState = usr.totp ? 'mfa_pending' : 'active';
      return ok({ state: state.sessionState, csrf: state.csrf, ...(state.sessionState === 'active' ? { me: meBody() } : {}) });
    }
    if (path === '/api/auth/totp' && method === 'POST') {
      if (state.sessionState !== 'mfa_pending') return problem(401, 'unauthenticated', 'Sign in first.');
      if (body.code !== '123456') return problem(401, 'bad_code', "That code didn't work. Check the time on your phone and try the newest code.");
      state.sessionState = 'active'; state.csrf = 'b'.repeat(64);
      return ok({ state: 'active', csrf: state.csrf, me: meBody() });
    }
    if (path === '/api/me') {
      if (!state.email) return problem(401, 'unauthenticated', 'Sign in first.');
      if (state.revoked) return problem(401, 'unauthenticated', "You've been signed out on this device. Ask Hamza for a new link.", { sign_in: 'link' });
      return ok(meBody());
    }
    if (path === '/api/auth/logout' && state.logoutFails) return problem(403, 'csrf_failed', 'Security check failed. Reload the page.'); // V1.2 D9: fails every time
    if (path === '/api/auth/logout') { state.email = null; state.sessionState = null; state.kind = 'password'; return { status: 204 }; }
    // One-tap device links: devicetoken (free browser), devicetoken-here (someone else is signed in here).
    if (path.startsWith('/api/invite/devicetoken')) {
      const hereT = path.endsWith('-here');
      if (method === 'GET') return ok({ purpose: 'device', name: 'Bea', expires_at: iso(DAY), device_days: 90, here: hereT ? 'someone_else' : null, ...(hereT ? { here_name: 'Hamza' } : {}) });
      if (body.sign_in !== true) return problem(400, 'validation_failed', 'Some details need fixing.', { fields: { sign_in: 'Tap "Sign in on this device".' } });
      if (hereT) return problem(409, 'signed_in_here', 'Hamza is signed in on this device. This link is for Bea: open it on their own phone or laptop.', { here: 'someone_else', here_name: 'Hamza' });
      state.email = 'bea@example.test'; state.sessionState = 'active'; state.kind = 'device'; state.csrf = 'c'.repeat(64);
      return ok({ state: 'active', csrf: state.csrf, me: meBody() });
    }
    if (path.startsWith('/api/invite/')) {
      if (method === 'GET') return path.endsWith('/goodtoken') ? ok({ purpose: 'invite', name: 'Amy', email: 'amy@example.test', expires_at: iso(DAY), password_rules: { min_length: 11 } }) : problem(404, 'invite_invalid', 'Link not valid.');
      if ((body.password || '').length < 11) return problem(422, 'weak_password', 'At least 11 characters.', { fields: { password: 'At least 11 characters.' } });
      state.email = 'amy@example.test'; state.sessionState = 'active';
      return ok({ state: 'active', csrf: state.csrf, me: meBody() });
    }
    if (!state.email || state.sessionState !== 'active') return problem(401, 'unauthenticated', 'Sign in first.');
    if (state.revoked) return problem(401, 'unauthenticated', "You've been signed out on this device. Ask Hamza for a new link.", { sign_in: 'link' });
    if (state.kind === 'device' && ['/api/auth/unlock', '/api/auth/reauth', '/api/me/password', '/api/me/totp/setup', '/api/me/totp/enable', '/api/me/totp/disable'].includes(path)) {
      return problem(403, 'ask_owner', "You sign in with Hamza's link, so there's no password here. Ask Hamza.");
    }
    if (path === '/api/auth/unlock') { if (body.password !== u.password) return problem(401, 'bad_credentials', 'Password not right.'); state.idle = false; return ok({ ok: true }); }
    if (state.idle) return problem(401, 'idle_locked', 'Locked after 30 minutes. Enter your password to carry on.');
    if (path === '/api/auth/reauth') {
      // B5 (V36): with the code on, only a code (or a 12-digit recovery code, which the one box sends as the password) re-auths.
      const rec = /^\d{12}$/.test(String(body.password || '').replace(/\s/g, ''));
      if (u.totp && body.code === undefined && !rec) return problem(400, 'validation_failed', 'Your 2-step code is on, so enter the 6-digit code from your authenticator app (or one of your recovery codes), not your password.');
      if (body.password !== u.password && body.code !== '123456' && !rec) return problem(401, 'bad_credentials', 'Password not right.');
      state.reauthUntil = Date.now() + 5 * MIN; return ok({ reauth_until: iso(5 * MIN) });
    }
    // B5 (V35): setting up or moving the code needs a re-auth; turning it on gives ten recovery codes, once.
    if (path === '/api/me/totp/setup') {
      if (Date.now() > state.reauthUntil) return problem(403, 'reauth_required', 'Enter your password or code to change your authenticator.');
      return ok({ secret: 'ABCD EFGH IJKL MNOP QRST UVWX YZ23 4567', otpauth_uri: 'otpauth://totp/test', qr_svg_data_uri: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciLz4=' });
    }
    if (path === '/api/me/totp/enable') {
      if (body.code !== '123456') return problem(401, 'bad_code', "That code didn't work.");
      u.totp = true; state.recoveryShown = (state.recoveryShown || 0) + 1;
      return ok({ state: 'active', totp_enabled: true, recovery_codes: Array.from({ length: 10 }, (_, i) => `1000 2000 30${String(i).padStart(2, '0')}`) });
    }
    // B7: export one person / erase a sign-up (owner, re-auth, the name typed).
    const priv = path.match(/^\/api\/leads\/([^/]+)\/(export|erase)$/);
    if (priv && method === 'POST') {
      if (u.role !== 'owner') return problem(403, 'forbidden', "You can't do that.");
      if (Date.now() > state.reauthUntil) return problem(403, 'reauth_required', 'Enter your password or code to carry on.');
      const l = leads.find((x) => x.id === priv[1]);
      if (!l) return problem(404, 'not_found', 'No such person.');
      if (priv[2] === 'export') { if (!body.reason) return problem(400, 'validation_failed', 'Say why.'); state.exported = l.id; return ok({ contact: { name: l.name, phone: l.phone }, people: [], history: [], messages: [] }); }
      if (String(body.confirm || '').trim().replace(/\s+/g, ' ').toLowerCase() !== l.name.toLowerCase()) return problem(400, 'validation_failed', 'Type their name exactly as shown to confirm.');
      state.erased = l.id;
      state.eraseBody = body;
      return ok({ erased: true, id: l.id, persons: 1, still_to_do: ['Delete the lead in Meta\'s Leads Center (Meta Business Suite › Leads Center).'] });
    }
    if (path === '/api/session/touch') return { status: 204 };
    if (path === '/api/session/device') { state.clinicDevice = !!body.is_clinic_device; return ok({ is_clinic_device: state.clinicDevice }); }
    if (path === '/api/me/rules-ack') { state.rulesAck[state.email] = iso(); return ok({ rules_ack_at: iso() }); }
    if (path === '/api/me/practice-card') { state.practiceDismissed[state.email] = iso(); return ok({ practice_card_dismissed_at: iso() }); }
    if (path === '/api/me/sessions') return ok({ sessions: [{ id: 1, current: true, created_at: iso(-HOUR), last_seen_at: iso(), ip: '127.0.0.1', device: state.kind === 'device' ? 'Safari on iPhone' : 'Chrome on Windows', is_clinic_device: true, is_handset: false, kind: state.kind, expires_at: iso(state.kind === 'device' ? 90 * DAY : 12 * HOUR) }] });

    // home
    if (path === '/api/shell') return ok({ server_time: iso(), calling: state.calling, claude: state.heartbeat || { heartbeat: 'ok', last_run_at: at(0, '09:05'), text: 'Claude checked 09:05' },
      counts: { ring_next: eligible().length, follow_ups: 2, callbacks_due: 2 + (state.missedCb ? 1 : 0), replies: 1, needs_you: flags.filter((f) => f.assignee === 'owner').length, my_callbacks_today: 1 }, banners: [] });
    if (path === '/api/today') {
      const el = eligible();
      return ok({
        date_label: 'Monday 16 November', greeting_name: u.name, calling: state.calling,
        ring_next: { count: el.length, first_up: el[0] ? { lead_id: el[0].id, name: el[0].name, why: (WHY[el[0].id]?.text || '').split(' (')[0].toLowerCase() } : null, closed_text: state.calling.open ? null : 'Calls open at 08:00. First up: 2 call-backs at 09:30.' },
        tiles: [{ key: 'callbacks-today', label: 'call-backs today', count: 2, alert: false }, { key: 'family-to-get', label: 'family to get', count: 2, alert: false },
          { key: 'replies', label: 'replies to check', count: 1, alert: false }, { key: 'new_since', label: 'new since Saturday', count: 3, alert: false }],
        missed_callbacks: state.missedCb ? [{ at: at(-1, '14:00'), lead: findLead(id(2)), booked_by: AMY, assigned_to: null, status: 'missed', note: null }] : [],
        finish_these: state.finishThese ? [{ lead: findLead(id(3)), dial_id: id(901), rang_at: at(-1, '16:43') }] : [], callbacks_today: [findLead(id(1)), findLead(id(6))].map((l) => ({ at: l.next_step?.at || iso(), lead: l, booked_by: AMY, assigned_to: l.next_step?.assigned_to || null, status: l.id === id(6) ? 'after_shift' : 'due', note: l.next_step?.said || null })).filter((c) => c.lead.next_step),
        lists: LISTS().filter((x) => ['missing-dob', 'three-no-answers', 'wrong-number', 'stuck', 'going-in', 'dentally-errors'].includes(x.key)),
        my_day: { dialled: state.done.size, reached: 0, details_people: 0, callbacks: { kept: 0, due: 2 }, whatsapps: 0, emails: 0, notes: 0, outcome_no_dial: 0, skips: 0 },
        claude_line: 'Claude, 09:05: added 3 sign-ups, 2 into Dentally, 0 problems', needs_you: u.role === 'owner' ? flags.filter((f) => f.assignee === 'owner') : undefined,
        practice_card: !state.practiceDismissed[state.email] && u.role === 'reception', sunday_text: null, shift_banner: null, empty_text: el.length ? null : 'Everyone due today has been rung. Next call-back: 17:30, Callum Rennie.',
      });
    }
    if (path === '/api/overview') {
      if (u.role !== 'owner') return problem(403, 'forbidden', 'Owner only.');
      return ok({ date_label: 'Monday 16 November', updated_at: iso(), calling: state.calling, claude: { heartbeat: 'ok', last_run_at: at(0, '09:05'), text: 'Claude ✓ ran 09:05 · 3 new · 0 errors' },
        tiles: [
          { key: 'signups_today', value: 3, unit: null, label: 'sign-up forms today', sub: null, compare: { delta: 1, better: true, text: '1 more than at 09:20 yesterday' }, link: { list: 'ring-today', header: '3 people signed up today · 2 from Ad A, 1 website' } },
          { key: 'cost_per_complete', value: null, unit: 'pence', label: 'per complete person', sub: 'Waiting for ad data', compare: null, link: null },
          { key: 'people_complete', value: 81, unit: '%', label: 'people complete', sub: '9 of 11 ✓ in Dentally', compare: { delta: -2, better: false, text: '2 points lower than yesterday' }, link: { list: 'missing-dob' } },
          { key: 'reply_time', value: 52, unit: 'minutes', label: 'to answer a reply (median)', sub: 'oldest 2h 10m', compare: null, link: { list: 'replies' } }],
        needs_you: flags.filter((f) => f.assignee === 'owner'),
        team_now: [{ user: AMY, status: 'on_call', since: iso(-4 * MIN), dialled: 31, reached: 14, details: 9, callbacks: { kept: 5, due: 6 }, overdue: 3 }, { user: HAMZA, status: 'idle', since: iso(-12 * MIN), dialled: 2, reached: 2, details: 2, callbacks: { kept: 0, due: 0 }, overdue: 1 }],
        queue: state.noShifts ? { to_ring: eligible().length, estimate_minutes: 190, shift_left_minutes: null, shifts_set: false, text: `${eligible().length} to ring ≈ 3h 10m · Set your shifts to see if it fits.` }
          : { to_ring: eligible().length, estimate_minutes: 190, shift_left_minutes: 150, shifts_set: true, text: '▲ About 40 min more than the shift' }, by_source: null });
    }
    if (path === '/api/my-day') return ok({ dialled: state.done.size, reached: 0, details_people: 0, callbacks: { kept: 0, due: 2 }, whatsapps: 0, emails: 0, notes: 0, outcome_no_dial: 0, skips: 0 });
    if (path === '/api/lists') return ok({ lists: LISTS() });
    if (path === '/api/flags' && method === 'GET') return ok({ flags: flags.filter((f) => !q.get('kind') || f.kind === q.get('kind')) });
    const fr = path.match(/^\/api\/flags\/([^/]+)\/resolve$/);
    if (fr) { const i = flags.findIndex((f) => f.id === fr[1]); if (i < 0) return problem(404, 'not_found', 'Gone.'); const [f] = flags.splice(i, 1); return ok({ flag: { ...f, resolved_at: iso() } }); }

    // people
    if (path === '/api/people') {
      // B4: search text comes in a POST body, never in the address.
      if (method === 'GET' && q.has('q')) return problem(400, 'validation_failed', 'Send search text in the body of POST /api/people.');
      if (method === 'POST') q = new URLSearchParams(Object.entries(body || {}).map(([k, v]) => [k, String(v)]));
      let rows = visibleLeads().filter((l) => !l.stop.all || q.get('list') === 'stopped');
      const list = q.get('list');
      if (list === 'missing-dob') rows = rows.filter((l) => l.needs.some((n) => n.need === 'dob'));
      if (list === 'stopped') rows = visibleLeads().filter((l) => l.stop.all);
      if (list === 'ring-today') rows = eligible();
      if (list === 'family-to-get') rows = rows.filter((l) => l.placeholders > 0);
      if (q.get('stage')) rows = rows.filter((l) => l.stage === q.get('stage'));
      if (q.get('q')) { const t = q.get('q').toLowerCase(); rows = visibleLeads().filter((l) => l.name.toLowerCase().includes(t) || (l.phone || '').replace(/\s/g, '').includes(t.replace(/\D/g, '') || '@@')); }
      if (q.get('source')) rows = rows.filter((l) => l.source === q.get('source'));
      if (q.get('sort') === 'oldest') rows = [...rows].sort((a, b) => a.signed_up_at.localeCompare(b.signed_up_at));
      if (q.get('sort') === 'signed_up' || q.get('sort') === 'newest') rows = [...rows].sort((a, b) => b.signed_up_at.localeCompare(a.signed_up_at));
      if (q.get('sort') === 'az') { const sur = (l) => (l.name || '').trim().split(/\s+/).pop().toLowerCase(); rows = [...rows].sort((a, b) => sur(a).localeCompare(sur(b))); }
      if (q.get('not_rung')) rows = rows.filter((l) => !l.attempts?.total);
      if (list === 'on-hold') rows = visibleLeads().filter((l) => l.hold);
      return ok({ header: list ? `${rows.length} people · ${list}` : `${rows.length} sign-ups`, total: rows.length, people_total: rows.reduce((n, l) => n + l.household_size, 0), everyone: visibleLeads().filter((l) => !l.stop.all).length, page: 1, per_page: 100, rows });
    }
    if (path === '/api/search') {
      if (method !== 'POST') return problem(405, 'method_not_allowed', 'Method not allowed.');
      const t = String(body.q || '').trim();
      const digits = t.replace(/\D/g, '');
      const rows = digits.length >= 4 ? visibleLeads().filter((l) => (l.phone_e164 || '').replace(/\D/g, '').replace(/^44/, '0').includes(digits.replace(/^44/, '0')))
        : visibleLeads().filter((l) => l.name.toLowerCase().includes(t.toLowerCase()) || (persons[l.id] || []).some((p) => `${p.first_name} ${p.last_name}`.toLowerCase().includes(t.toLowerCase())) || (l.postcode || '').replace(/\s/g, '').toLowerCase() === t.replace(/\s/g, '').toLowerCase());
      return ok({ q: t, kind: digits.length >= 4 ? 'digits' : 'text', rows, add_prefill: rows.length ? null : digits.length >= 4 ? { phone: '07700 ' + digits.slice(-6) } : { name: t }, empty_text: rows.length ? undefined : `No one matches '${t}'. Try the last 6 digits of their number, or their postcode.` });
    }
    // V1.2 B2: Add someone's live duplicate check (same mobile or same email; nothing written).
    if (path === '/api/duplicate-check' && method === 'POST') {
      const d = String(body.phone || '').replace(/\D/g, '').replace(/^44/, '0');
      const m = d.length >= 10 ? visibleLeads().filter((l) => (l.phone_e164 || '').replace(/\D/g, '').replace(/^44/, '0') === d.replace(/^0?/, '0')) : [];
      return ok({ matches: m.map((l) => ({ id: l.id, name: l.name, why: 'same mobile', source: l.source, signed_up_at: l.signed_up_at, stage: l.stage, stopped: l.stop.all })) });
    }
    if (path === '/api/leads' && method === 'POST') {
      const l = lead(++state.seq, { name: body.name, phone: body.phone || null, source: body.source, manual: true, signed_up_at: iso(), form: { people: body.form_people, who_for: body.who_for, registered_elsewhere: null } });
      persons[l.id] = [person(++state.seq, { first_name: body.name.split(' ')[0], last_name: body.name.split(' ').slice(1).join(' '), postcode: body.postcode || null })];
      recompute(l); leads.push(l);
      return ok({ lead: l }, 201);
    }
    const lm = path.match(/^\/api\/leads\/([^/]+)(\/[^?]*)?$/);
    if (lm) {
      const l = findLead(lm[1]);
      if (!l) return problem(404, 'not_found', 'Not found.');
      const sub = lm[2] || '';
      if (!sub && method === 'GET') return ok(detail(l));
      if ((method !== 'GET') && body && body.version !== undefined && body.version !== l.version && sub !== '/notes') return problem(409, 'version_conflict', 'Someone else changed this.', { current: l });
      // V1.2 F1/F3: what they've told us (one line per channel) and the old tracker's checks.
      if (!sub && method === 'PATCH' && ('told_us' in body || 'tracker_checks' in body)) {
        const LBL = { whatsapp: 'WhatsApp', messenger: 'Messenger', text: 'Text (Dentally)', email: 'Email', call: 'Calls' };
        for (const [c, t] of Object.entries(body.told_us || {})) {
          if (t && /\bNHS\b/i.test(t)) return problem(400, 'validation_failed', 'Check the highlighted fields.', { fields: { ['told_us.' + c]: 'Leave out other practice and group names, and wording we never use.' } });
          const rest = l.told_us.lines.filter((x) => x.channel !== c);
          l.told_us.lines = t ? [...rest, { channel: c, label: LBL[c], text: t, updated_at: iso(), updated_by: actor(u) }] : rest;
        }
        l.told_us.lines.sort((a, b) => Object.keys(LBL).indexOf(a.channel) - Object.keys(LBL).indexOf(b.channel));
        if (body.told_us) Object.assign(l.told_us, { updated_at: iso(), updated_by: actor(u), stale: !l.told_us.lines.length });
        if ('tracker_checks' in body) l.tracker_checks = (l.tracker_checks || []).filter((c) => (body.tracker_checks || []).includes(c));
        l.version++;
        return ok({ lead: l });
      }
      // V1.2 B9: Hold – don't call (a reason is required; null takes it off).
      if (!sub && method === 'PATCH' && 'hold' in body) {
        if (body.hold !== null && !String(body.hold).trim()) return problem(400, 'validation_failed', 'Check the highlighted fields.', { fields: { hold: 'Say why they are on hold (for example "Hamza to decide").' } });
        l.hold = body.hold !== null;
        l.hold_detail = l.hold ? { reason: String(body.hold).trim(), at: iso(), by: actor(u) } : null;
        addHistory(l, { kind: 'system', label: l.hold ? "On hold – don't call" : 'Hold taken off: back on the call lists' });
        l.version++;
        return ok({ lead: l });
      }
      const qa = sub.match(/^\/questions\/([^/]+)\/answered$/);
      if (qa && method === 'POST') {
        if (!(l.open_questions || []).some((q) => q.id === qa[1])) return problem(404, 'not_found', 'That question is already answered or no longer here.');
        l.open_questions = l.open_questions.filter((q) => q.id !== qa[1]);
        addHistory(l, { kind: 'note', label: 'Question answered' });
        return ok({ lead: l });
      }
      if (sub === '/stop') {
        if (body.channels.includes('all')) l.stop.all = true; else for (const c of body.channels) l.stop[c] = true;
        if (l.stop.all || l.stop.call) { l.phone = l.phone.slice(0, 7) + '•••••'; delete l.phone_e164; }
        for (const c of ['call', 'whatsapp', 'email']) if (l.stop.all || l.stop[c]) { l.allowed[c] = false; l.allowed.reasons[c] = 'Stop is on'; }
        l.stop_detail = { channels: body.channels, reason: body.note || null, how: body.how, by: actor(u), at: iso() }; l.version++;
        addHistory(l, { kind: 'stop', label: 'They said stop · everything' });
        return ok({ lead: l, cancelled_outbox: 1 });
      }
      if (sub === '/unstop') {
        if (u.role !== 'owner') return problem(403, 'forbidden', 'Only Hamza can undo Stop.');
        if (Date.now() > state.reauthUntil) return problem(403, 'reauth_required', 'Enter your password or code to carry on.');
        l.stop = { all: false, call: false, whatsapp: false, email: false }; l.phone = '07700 900' + l.id.slice(-3); l.phone_e164 = '+447700900' + l.id.slice(-3);
        l.allowed = { call: true, whatsapp: true, email: false, reasons: { call: null, whatsapp: null, email: 'No email address' } }; l.stop_detail = null; l.version++;
        return ok({ lead: l });
      }
      if (sub === '/details') { const err = applyDetails(l, body); if (err) return err; return ok({ lead: l, persons: persons[l.id], household_complete: l.household_complete, stage: l.stage, text_skipped: true, details_differ: [], warnings: [], next_step: l.next_step }); }
      if (sub === '/notes') { const a = addHistory(l, { kind: 'note', label: 'Note', text: body.text }); const f = /@hamza/i.test(body.text) ? { id: id(++state.seq), kind: 'ask_hamza' } : undefined; return ok({ activity: a, flag: f }); }
      if (sub === '/questions') { const a = SCRIPT(l).answers.find((x) => x.key === body.question_key); if (body.question_key === 'Q_PRIVATE' && !l.tags.some((t) => t.key === 'asked_private')) l.tags.push({ key: 'asked_private', label: 'Asked about private' }); return ok({ answer: a?.text, tag_added: body.question_key === 'Q_PRIVATE' ? 'asked_private' : null, opens: body.question_key === 'Q_OTHER' ? 'ask_hamza' : body.question_key === 'Q_DELETE' ? 'ask_hamza_erasure' : body.question_key === 'Q_FAMILY' ? 'family' : null }); }
      if (sub === '/tags') { l.tags.push({ key: body.tag_key, label: body.tag_key.replace(/_/g, ' ') }); l.version++; return ok({ lead: l }); }
      if (sub.startsWith('/tags/')) { l.tags = l.tags.filter((t) => t.key !== sub.slice(6)); l.version++; return ok({ lead: l }); }
      if (sub === '/stage') {
        if (body.stage === 'complete' && l.needs.length) { const n = l.needs[0]; return problem(422, 'not_allowed_now', `Still missing ${n.first_name ? n.first_name + "'s " : ''}${n.need === 'dob' ? 'DOB' : n.need === 'address' ? 'address' : 'family names'}.`, { missing: l.needs }); }
        if (body.stage === 'lost' && !body.lost_reason) return problem(400, 'validation_failed', 'Pick a reason.', { fields: { lost_reason: 'Pick a reason.' } });
        l.stage = body.stage; l.stage_days = 0; l.version++; if (body.no_more_contact) { l.stop.all = true; }
        return ok({ lead: l });
      }
      if (sub === '/next-step') {
        l.next_step = body.type === 'none' ? null : { type: body.type, at: body.at, band: body.band || null, note: body.note || null, said: body.said || null, assigned_to: AMY, booked_by: AMY, status: 'later', label: `${body.type === 'callback' ? 'Call-back' : 'Ring'} Tue` };
        l.version++; return ok({ lead: l, assigned_to: AMY, message: body.type === 'callback' && body.at > at(0, '17:00') ? '17:30 is after your shift, so it goes to Hamza.' : undefined });
      }
      if (sub === '/family-asked') { l.family_asked = true; l.version++; return ok({ lead: l }); }
      if (sub === '/ask-hamza') { const f = { ...flags[1], id: id(++state.seq), text: `${u.name} asks: "${body.note}"` }; flags.push(f); return ok({ flag: f }); }
      if (sub === '/whatsapp') {
        if (!l.allowed.whatsapp) return problem(422, l.phone_type === 'landline' ? 'landline' : 'stop_on', l.allowed.reasons.whatsapp || 'Not allowed.');
        const text = TEMPLATES(l).find((t) => t.key === body.template_key)?.body || '';
        return ok({ message_id: id(++state.seq), text, wa_url: `https://wa.me/${(l.phone_e164 || '').slice(1)}?text=${encodeURIComponent(text)}`, warnings: l.claude.will.length ? [{ code: 'claude_email_soon', text: `Claude is emailing ${l.first_name} at about 15:05. Still send WhatsApp?`, options: ['send_anyway', 'cancel_claude_email', 'dont_send'] }] : [] });
      }
      if (sub === '/texts') {
        const t = textsOf(l), b = String(body.body || '');
        if (t.blocked && !(t.can_override && body.override)) return problem(422, t.blocked.code === 'cap_reached' ? 'text_cap' : 'text_blocked', t.blocked.text, { reason: t.blocked.code, can_override: t.can_override });
        if (!b.trim()) return problem(400, 'validation_failed', 'Write the message first.', { fields: { body: 'Write the message first.' } });
        if (/[^\x20-\x5F\x61-\x7E\n£]/.test(b) || b.length > 160) return problem(400, 'validation_failed', 'Plain letters only, 160 at most.', { fields: { body: 'Plain letters only, 160 at most.' } });
        if (l.is_practice) return ok({ text: null, practice_text: 'Practice: nothing is sent. For a real person this text waits for Claude, who sends it through Dentally between 08:00 and 21:00.', texts: t });
        const x = { id: id(++state.seq), status: 'waiting', label: 'Waiting to send', reason: null, body: b, template_key: body.template_key || null, by: actor(u), at: iso(), sent_at: null, override: !!body.override, can_cancel: true };
        (state.texts[l.id] ||= []).push(x);
        addHistory(l, { kind: 'text', label: 'Text queued for Claude to send through Dentally', text: b });
        return ok({ text: x, texts: textsOf(l) });
      }
      if (sub === '/email') { const t = TEMPLATES(l).find((x) => x.key === body.template_key); return ok({ message_id: id(++state.seq), to: l.email, subject: t.subject, body: t.body, mailto_url: `mailto:${l.email}?subject=${encodeURIComponent(t.subject)}` }); }
      if (sub === '/inbound-call') { const a = addHistory(l, { kind: 'call_in', label: `They rang us · ${body.outcome}` }); return ok({ lead: l, activity_id: a.id, toast: 'Call in logged', undo_until: iso(10000), offer: null, next_try: null, flags: [] }); }
      if (sub === '/outcome') {
        if (body.lock_token !== 'lock-' + l.id) return problem(409, 'lock_held', 'Someone else has this person.', { held_by: HAMZA });
        const snap = snapshot(l);
        let toast = 'Logged', offer = null;
        const o = body.outcome, x = body.extra || {};
        // Like the real server (CONTRACT §15.2): a call outcome needs a dial or "Rang from another phone?".
        if (!['skip', 'ask_hamza'].includes(o) && !body.dial_id && body.dial_source !== 'other_phone') return problem(400, 'validation_failed', 'Rang from another phone?', { fields: { dial_id: 'Rang from another phone?' } });
        if (o === 'got_details') { const err = applyDetails(l, x.details); if (err) return err; toast = l.household_complete ? 'Saved: details sent' : 'Saved: some details still to get'; }
        else if (o === 'no_answer' || o === 'voicemail') { if (l.stage === 'new' || l.stage === 'awaiting') l.stage = 'tocall'; l.tries.today++; l.tries.since_reached++; toast = `${o === 'no_answer' ? 'No answer' : 'Voicemail'} logged · next try Tue afternoon`; offer = l.allowed.whatsapp ? { kind: 'whatsapp', template_key: 'W1' } : null; }
        else if (o === 'callback') { l.stage = 'callback'; l.next_step = { type: 'callback', at: x.at, band: null, note: null, said: x.said || null, assigned_to: HAMZA, booked_by: AMY, status: 'later', label: 'Call-back' }; toast = 'Call-back booked · goes to Hamza'; offer = null; }
        else if (o === 'wrong_number') { l.phone_status = 'wrong'; l.stage = 'awaiting'; l.allowed.call = false; l.allowed.whatsapp = false; l.allowed.reasons.call = 'Wrong number'; toast = 'Wrong number logged · Claude will email for the right number'; }
        else if (o === 'not_interested') { l.stage = 'lost'; if (x.no_more_contact) l.stop.all = true; toast = 'Not going ahead · all next steps cleared'; }
        else if (o === 'prefers_messages') { l.stage = 'awaiting'; toast = `Prefers ${x.channel === 'email' ? 'email' : 'WhatsApp'} · check for a reply Wed`; }
        else if (o === 'skip') toast = 'Skipped · back in Ring next at 11:20';
        else if (o === 'ask_hamza') toast = 'Sent to Hamza · hidden from your queue until he answers';
        else if (o === 'stop') { l.stop.all = true; toast = 'Stop is on · every send cancelled'; }
        l.version++;
        const a = addHistory(l, { kind: 'call_out', outcome: o, label: `Call · ${o.replace(/_/g, ' ')}`, undo_until: iso(10000) });
        state.snapshots[a.id] = snap; state.done.add(l.id);
        return ok({ lead: l, activity_id: a.id, toast, undo_until: iso(10000), offer, next_try: null, flags: [] });
      }
      return problem(404, 'not_found', 'No such route in the mock: ' + sub);
    }
    const tm = path.match(/^\/api\/texts\/([^/]+)\/cancel$/);
    if (tm) {
      for (const [lid, items] of Object.entries(state.texts)) {
        const x = items.find((i) => i.id === tm[1]);
        if (!x) continue;
        if (x.status !== 'waiting') return problem(422, 'not_allowed_now', 'This text is no longer waiting.');
        Object.assign(x, { status: 'not_sent', label: 'Not sent', reason: 'Cancelled before it went.', can_cancel: false });
        return ok({ text: x, texts: textsOf(findLead(lid)) });
      }
      return problem(404, 'not_found', 'No such text.');
    }
    if (path === '/api/numbers') return ok({ signups: leads.length - 1, people: 14, details_pct: 25, calls_7d: 6,
      by_day: [['Thu 12 Nov', 2], ['Fri 13 Nov', 3], ['Sat 14 Nov', 1], ['Sun 15 Nov', 0], ['Mon 16 Nov', 2]].map(([label, n], i) => ({ date: `2026-11-1${2 + i}`, label, n })),
      stages: [['new', 'New', 2], ['awaiting', 'Waiting for reply', 1], ['tocall', 'To call', 2], ['callback', 'Call back', 2], ['complete', 'On the list', 1], ['booked', 'Booked in', 0], ['lost', 'Not going ahead', 0]].map(([key, label, n]) => ({ key, label, n })),
      sources: [{ key: 'facebook', label: 'Facebook', n: 5 }, { key: 'website', label: 'Website', n: 2 }, { key: 'leaflet', label: 'Leaflet', n: 1 }],
      callers: [{ name: 'Amy', n: 5 }, { name: 'Hamza', n: 1 }], outcomes: [{ key: 'no_answer', label: 'No answer', n: 3 }, { key: 'got_details', label: 'Got details', n: 2 }, { key: 'callback', label: 'Call-back booked', n: 1 }],
      // v2 (redesign, design-mocks/08-numbers): targets from the owner's settings; money only for the owner.
      ...numbersV2(q.get('range') || 'today', u.role === 'owner'),
      // V1.2 C7/D2: ads and £ only for money.view; £ only once spend data exists; reception sees only her own calls line.
      ...(u.role === 'owner' ? { spend_known: !state.noSpend } : { ads: [], spend_known: false, calls_range: { ...numbersV2(q.get('range') || 'today', false).calls_range, by_caller: [{ name: 'Amy', n: 1 }] } }),
      signups_today: 3 });
    const pm = path.match(/^\/api\/persons\/([^/]+)\/reveal$/);
    if (pm) {
      state.reveals.push({ person: pm[1], field: body.field, view: body.view_id });
      const p = Object.values(persons).flat().find((x) => x.id === pm[1]);
      const yr = p?.birth_year || 1984;
      return ok(body.field === 'dob' ? { value: p?._dob || `${yr}-05-03`, words: p?._dob ? undefined : `Sunday 3 May ${yr}`, reveal_until: iso(5 * MIN) } : { value: p?._line1 || '14 Example Road', reveal_until: iso(5 * MIN) });
    }
    if (path === '/api/callback-options') {
      const a = q.get('at');
      if (!a) return ok({ quick: quick(), check: null });
      const h = new Date(a).getUTCHours();
      const okT = h >= 8 && (h < 20 || (h === 20 && new Date(a).getUTCMinutes() <= 45)) && new Date(a).getUTCDay() !== 0;
      return ok({ quick: quick(), check: { at: a, ok: okT, reason: okT ? undefined : 'Call-backs are 08:00–20:45, and not on Sundays.', assignee: h >= 17 ? HAMZA : AMY } });
    }
    const mc = path.match(/^\/api\/messages\/([^/]+)\/confirm$/);
    if (mc) return ok({ lead: leads[0] });
    if (path === '/api/templates') return ok({ templates: TEMPLATES(q.get('lead_id') ? findLead(q.get('lead_id')) : null).filter((t) => !q.get('channel') || t.channel === q.get('channel')) });
    if (path === '/api/script') return q.get('lead_id') ? ok(SCRIPT(findLead(q.get('lead_id')))) : problem(400, 'validation_failed', 'Which person?', { fields: { lead_id: 'Which person?' } });
    if (path === '/api/board') {
      const lanes = ['new', 'awaiting', 'tocall', 'callback', 'complete', 'booked', 'lost'].map((s) => {
        const cards = visibleLeads().filter((l) => l.stage === s);
        const label = { new: 'New', awaiting: 'Waiting for reply', tocall: 'To call', callback: 'Call back', complete: 'On the list', booked: 'Booked in', lost: 'Not going ahead' }[s];
        const hint = { new: 'signed up, nobody yet', awaiting: 'Claude asked for details', tocall: 'no reply, give a ring', callback: 'asked for a set time', complete: 'details complete', booked: 'appointment made (after we open)', lost: 'not interested, moved away or duplicate' }[s];
        return { stage: s, label, hint, count: cards.length, stuck: cards.filter((c) => c.stage_days >= 3).length, oldest_days: cards.length ? Math.max(...cards.map((c) => c.stage_days)) : null, folded: ['complete', 'booked', 'lost'].includes(s), cards };
      });
      return ok({ mode: 'waiting_list', lanes });
    }

    // ring next
    function mockInCat(l, c) { return c === 'dob' ? (l.needs.some((n) => n.need === 'dob' || n.need === 'name_and_dob') || !(persons[l.id] || []).some((p) => p.role === 'main' && p.has_dob))
        : c === 'address' ? !(persons[l.id] || []).some((p) => p.role === 'main' && p.has_address)
        : c === 'family' ? (l.placeholders > 0 && !l.family_closed)
        : c === 'anyone_else' ? (l.household_size > 1 && !l.placeholders) : c === 'never_asked' ? l.household_size <= 1 : true; }
    if (path === '/api/queue') {
      // Calls tabs (Dec 2026): by what the person still needs.
      // One tab per person, as the server (7 Dec): the first need in the order dob, address, family, anyone else, never asked.
      const inCat = (l, c) => c === 'all' || ['dob', 'address', 'family', 'anyone_else', 'never_asked'].find((k) => mockInCat(l, k)) === c;
      const cat = q.get('category') || 'all';
      const el = eligible();
      const categories = Object.fromEntries(['all', 'dob', 'address', 'family', 'anyone_else', 'never_asked'].map((c) => [c, el.filter((l) => inCat(l, c)).length]));
      let rows = [...el, findLead(id(4))].filter((v, i, a) => a.indexOf(v) === i).filter((l) => inCat(l, cat));
      if (q.get('sort') === 'newest') rows = [...rows].sort((a, b) => b.signed_up_at.localeCompare(a.signed_up_at));
      if (q.get('sort') === 'oldest') rows = [...rows].sort((a, b) => a.signed_up_at.localeCompare(b.signed_up_at));
      if (q.get('source')) rows = rows.filter((l) => l.source === q.get('source'));
      return ok({ calling: state.calling, total: el.filter((l) => inCat(l, cat)).length, rows: rows.map((l) => ({ lead: l, why_now: WHY[l.id] })), hidden_count: 2,
        closed_reason: state.calling.open ? null : 'outside_window', category: cat, categories, sort: q.get('sort') || 'best' });
    }
    if (path === '/api/queue/hidden') return ok({ rows: [{ lead: findLead(id(4)), reason: 'locked', text: 'On Hamza\'s call', back_at: null }, { lead: findLead(id(5)), reason: 'stop', text: 'Stop', back_at: null }] });
    if (path === '/api/queue/claim') {
      if (!state.calling.open) return problem(422, 'outside_window', 'Calls open at 08:00.');
      if (body.practice) return ok({ card: card(findLead(id(8))) });
      if (body.lead_id) { const l = findLead(body.lead_id); if (l.lock && !l.lock.mine) return problem(409, 'lock_held', `${l.lock.user.name} is on this call.`, { held_by: l.lock.user, since: l.lock.since }); return ok({ card: card(l, 1, body.category) }); }
      const el = eligible().filter((l) => (!l.lock || l.lock.mine) && ((body.category || 'all') === 'all' || ['dob', 'address', 'family', 'anyone_else', 'never_asked'].find((k) => mockInCat(l, k)) === body.category));
      if (!el.length) return ok({ card: null, empty_text: 'Everyone due today has been rung. Next call-back: 17:30, Callum Rennie.' });
      return ok({ card: card(el[0], 1, body.category) });
    }
    if (/^\/api\/locks\/[^/]+\/(renew|release|break)$/.test(path)) return path.endsWith('release') ? { status: 204 } : ok({ expires_at: iso(3 * MIN), broken: true });
    if (path === '/api/dials') { const l = findLead(body.lead_id); return ok({ dial_id: id(++state.seq), started_at: iso(), lock_expires_at: iso(10 * MIN), ...(l.is_practice ? { practice_text: 'Practice: this would ring 07700 900000' } : { tel_url: 'tel:' + l.phone_e164 }), warnings: [] }, 201); }
    if (/^\/api\/dials\/[^/]+\/returned$/.test(path)) return ok({ away_seconds: 180, label: 'Rang 09:20 · away 3 min' });
    if (/^\/api\/dials\/[^/]+\/abandon$/.test(path)) return { status: 204 };
    const um = path.match(/^\/api\/activity\/([^/]+)\/undo$/);
    if (um) {
      const snap = state.snapshots[um[1]];
      if (!snap) return problem(422, 'undo_expired', 'Too late to undo.');
      const l = findLead(snap.l.id); Object.assign(l, snap.l); persons[l.id] = snap.p; state.done.delete(l.id); delete state.snapshots[um[1]];
      return ok({ lead: l, toast: 'Undone' });
    }
    if (path === '/api/finish-these') return ok({ rows: [] });

    // owner admin
    if (path === '/api/users' && method === 'POST') {
      if (Date.now() > state.reauthUntil) return problem(403, 'reauth_required', 'Enter your password or code to carry on.');
      state.created.push(body);
      const link = body.sign_in_method === 'link';
      return ok({ user: { id: id(950 + state.created.length), name: body.name, email: body.email, role: body.role, sign_in_method: body.sign_in_method, active: true, has_password: false, totp_enabled: false, locked_until: null, last_login_at: null, last_seen_at: null, rules_ack_at: null, version: 1, open_link: null, devices: 0 },
        link: { url: `http://127.0.0.1/invite/${link ? 'devicetoken' : 'goodtoken'}`, purpose: link ? 'device' : 'invite', expires_at: iso(DAY), ...(link ? { device_days: 90, device_idle_days: 30 } : {}) } });
    }
    if (path === '/api/users') { if (u.role !== 'owner') return problem(403, 'forbidden', 'Owner only.'); return ok({ users: Object.values(users).map((x) => ({ id: x.id, name: x.name, email: x.email, role: x.role, sign_in_method: x.link ? 'link' : 'password', active: true, has_password: !x.link, totp_enabled: x.totp, locked_until: null, last_login_at: iso(-HOUR), last_seen_at: x.link ? null : iso(-MIN), rules_ack_at: state.rulesAck[x.email], version: 1, open_link: null, devices: x.link ? state.devices.length : 0 })) }); }
    const us = path.match(/^\/api\/users\/([^/]+)\/sessions(?:\/([^/]+)\/revoke)?$/);
    if (us) {
      if (u.role !== 'owner') return problem(403, 'forbidden', 'Owner only.');
      if (!us[2]) return ok({ sessions: us[1] === id(903) ? state.devices : [] });
      state.devices = state.devices.filter((d) => d.id !== us[2]);
      return ok({ signed_out: 1 });
    }
    if (/^\/api\/users\/[^/]+\/sign-out-everywhere$/.test(path)) { const n = state.devices.length; state.devices = []; return ok({ signed_out: n }); }
    if (/^\/api\/users\/[^/]+$/.test(path) && method === 'PATCH') {
      if (Date.now() > state.reauthUntil) return problem(403, 'reauth_required', 'Enter your password or code to carry on.');
      const x = Object.values(users).find((v) => path.endsWith('/' + v.id));
      if (x && body.sign_in_method) x.link = body.sign_in_method === 'link';
      state.patched = body;
      return ok({ user: { id: x?.id } });
    }
    if (/^\/api\/users\/[^/]+\/link$/.test(path)) { if (Date.now() > state.reauthUntil) return problem(403, 'reauth_required', 'Enter your password or code to carry on.'); return ok({ link: { url: 'http://127.0.0.1/invite/goodtoken', purpose: body.purpose, expires_at: iso(DAY), ...(body.purpose === 'device' ? { device_days: 90, device_idle_days: 30 } : {}) } }); }
    if (path === '/api/shifts') return ok({ shifts: [{ user_id: AMY.id, name: 'Amy', patterns: [1, 2, 3, 4, 5].map((d) => ({ weekday: d, start: '09:00', end: '17:00' })) }, { user_id: HAMZA.id, name: 'Hamza', patterns: [1, 2, 3, 4].map((d) => ({ weekday: d, start: '18:00', end: '20:00' })) }] });
    if (path === '/api/settings' && method === 'PATCH' && Object.keys(body).some((k) => TARGET_KEYS.includes(k))) {
      if (u.role !== 'owner') return problem(403, 'forbidden', 'Owner only.');
      const bad = {};
      for (const [k, v] of Object.entries(body)) {
        if (k === 'goal_date') { if (v !== null && !/^\d{4}-\d{2}-\d{2}$/.test(v)) bad[k] = 'A date like 2027-01-31.'; }
        else if (v !== null && (!Number.isInteger(v) || v < 1 || (k === 'target_complete_pct' && v > 100))) bad[k] = 'A whole number.';
      }
      if (Object.keys(bad).length) return problem(400, 'validation_failed', 'Some details need fixing.', { fields: bad });
      Object.assign(state.targets, body);
      state.targetPatches.push(body);
    }
    if (path === '/api/settings') {
      // "Owner 2FA required" (owner_2fa_required): owner only, off after a fresh install; changing it needs a re-auth.
      if (method === 'PATCH' && 'owner_2fa_required' in body) {
        if (u.role !== 'owner') return problem(403, 'forbidden', 'Owner only.');
        if (Date.now() > state.reauthUntil) return problem(403, 'reauth_required', 'Enter your password or code to change whether owners need a code.');
        state.owner2fa = body.owner_2fa_required === true;
      }
      const s = { calling_window_start: '08:00', calling_window_end: '21:00', last_callback_time: '20:45', practice_mode: 'waiting_list', claude_paused: false, hold_text_minutes: 60, cooloff_hours: 3 };
      return ok({ settings: u.role === 'owner' ? { ...s, owner_2fa_required: state.owner2fa } : s, editable: u.role === 'owner' ? ['calling_window_start', 'calling_window_end', 'last_callback_time', 'hold_text_minutes', 'cooloff_hours', 'owner_2fa_required'] : [] });
    }
    if (path === '/api/audit') return ok({ items: [
      ...(q.get('hide_locks') === '1' ? [] : [{ seq: 1043, at: iso(-MIN / 2), who: 'Amy', actor_type: 'user', action: 'lock_claim', entity: 'lead', entity_id: id(2), changes: [{ field: 'lock_expires_at', before: null, after: iso(5 * MIN) }], reason: null }]),
      { seq: 1042, at: iso(-MIN), who: 'Amy', actor_type: 'user', action: 'stop_set', entity: 'lead', entity_id: id(5), changes: [{ field: 'stop_all', before: false, after: true }, { field: 'stop_reason', hidden: true }], reason: null },
      { seq: 1041, at: iso(-2 * MIN), who: 'Amy', actor_type: 'user', action: 'view_sensitive', entity: 'person', entity_id: id(12), changes: [{ field: 'dob', hidden: true }], reason: null },
      { seq: 1040, at: iso(-3 * MIN), who: 'Claude', actor_type: 'claude', action: 'import_row', entity: 'lead', entity_id: id(1), changes: [{ field: 'stage', before: null, after: 'callback' }], reason: 'Claude (import)' },
    ], next_before: null, head: { seq: 1042, hash: 'f'.repeat(64) } });
    if (path === '/api/audit/verify') return ok({ ok: true, checked: 1042, head_seq: 1042, head_hash: 'f'.repeat(64), broken_at: null, problem: null });
    if (path === '/api/claude/status') return ok({ heartbeat: 'ok', last_run: { id: id(800), started_at: at(0, '09:05'), finished_at: at(0, '09:08'), next_expected_at: at(0, '10:05'), status: 'ok', counts: {}, errors: [], error_count: 0 }, next_expected_at: at(0, '10:05'), paused: false, runs: [] });
    if (path === '/api/rules') return ok({ rules: [{ key: 'L1', name: 'Stop silences everything: calls, WhatsApp, email and texts, Claude included', enabled: true, locked: true, runs: 'instant', params: null }, { key: 'L3', name: 'One opener text per person (from the sign-up form). Staff texts only through Claude and Dentally: 08:00–21:00, 160 plain characters, 3 per person', enabled: true, locked: true, runs: 'instant', params: null }, { key: 'R1', name: 'New sign-up → Claude sends one email now and one text, then waits 2 days', enabled: true, locked: false, runs: 'claude', params: null }] });
    if (path === '/api/claude/tokens') return ok({ tokens: [{ id: id(990), name: 'Claude', kind: 'claude', hint: 'kd_AbCdEf…', scopes: [{ scope: 'leads:read', expires_at: null, active: true }, { scope: 'outbox:run', expires_at: null, active: true }], created_at: iso(-DAY), last_used_at: at(0, '09:05'), revoked_at: null }] });
    if (path === '/api/team') return ok({ day: 'today', people: [{ user: AMY, first_action_at: at(0, '08:58'), last_action_at: iso(-MIN), rota: '09:00–17:00', dialled: 31, reached: 14, reach_pct: 45, details_people: 9, family_added: 4, whatsapps: 6, emails: 2, notes: 4, replies_handled: 5, callbacks: { kept: 5, due: 6, missed: [{ initials: 'C.R.', at: at(0, '08:45') }] }, overdue: 3, dialled_no_outcome: 1, outcome_no_dial: 2, skips: { total: 2, by_reason: { needs_hamza: 1, not_now: 1 } }, sensitive_views: 14, calls_per_hour: { '09': 5 } }], claude: { runs: 2, ok: 2, added: 3, into_dentally: 2, texts: 1, emails: 3 } });
    if (path.startsWith('/api/meta/')) return metaRoute(method, path, body, u);
    return problem(501, 'not_implemented', `Mock has no ${method} ${path}`);
  }
  // ------------------------------------------------------------ §17 Settings › Meta connection (owner). The mock keeps
  // hints only, never a pasted value, exactly as the server answers.
  const meta = {
    version: 1, page: null, app_id: null, verified: null, subscribed: false, last_test: null,
    secrets: { app_secret: null, system_user_token: null, page_token: null, verify_token: null, capi_token: null },
    settings: { meta_leads_live: false, meta_opener_by_sheet: true, meta_poll_minutes: 5, meta_inline_process: false, meta_sheet_alerts: false, meta_capi_enabled: false, meta_capi_dataset_id: '1640383664300956' },
    forms: [], writes: [],
  };
  state.meta = meta;
  const LABELS = { app_secret: 'App secret', system_user_token: 'System user token', page_token: 'Page token (made from the system user token)', verify_token: 'Webhook verify token', capi_token: 'Conversions API token' };
  const metaStatus = () => {
    const sec = (k) => meta.secrets[k];
    const area = (key, label, light, detail, fix = null) => ({ key, label, light, detail, fix });
    const live = meta.settings.meta_leads_live;
    return {
      graph_version: 'v27.0', send_live_on_server: false,
      server: { curl: true, post_max_size: '2M', max_allowed_packet: 16777216, finish_request: true, memory_limit: '256M' },
      areas: [
        area('server', 'Server', 'ok', 'cURL ✓ · post_max_size 2M · max_allowed_packet 16M · finish_request ✓ · memory 256M'),
        sec('app_secret') && meta.app_id ? area('app', 'App and webhook', meta.verified ? 'ok' : 'warn', 'Last event never · 0 failed signature checks today · 0 unknown-asset events', meta.verified ? null : 'Make a verify token and connect the webhook in the App Dashboard (Webhooks › Page › leadgen).') : area('app', 'App and webhook', 'off', 'Not set up', 'Paste the app secret, then press Find my Page and forms.'),
        meta.page ? area('leads', 'Instant sign-ups', !live ? 'off' : meta.subscribed ? 'ok' : 'down', `${meta.subscribed ? 'Page subscribed' : 'Page not subscribed'} · last sign-up never · last 5-minute check never · the 5-minute check caught 0 sign-ups the instant link missed (24 h)${live ? '' : ' · switched off'}`, meta.subscribed ? null : 'Press Connect Page.') : area('leads', 'Instant sign-ups', 'off', 'Not set up'),
        sec('system_user_token') ? area('tokens', 'Keys', 'ok', 'System user token: Never expires · 8 permissions · Require app secret: on ✓') : area('tokens', 'Keys', 'off', 'Not set up'),
        meta.settings.meta_capi_enabled ? area('capi', 'Lead quality to Meta', 'ok', 'Last sent never · 0 waiting · last error none') : area('capi', 'Lead quality to Meta', 'off', 'Off'),
        area('whatsapp', 'WhatsApp', 'off', 'Coming later'), area('messenger', 'Messenger', 'off', 'Coming later'), area('instagram', 'Instagram', 'off', 'Coming later'),
      ],
      secrets: Object.keys(LABELS).map((k) => ({ key: k, label: LABELS[k], set: !!sec(k), pasted: ['app_secret', 'system_user_token', 'capi_token'].includes(k), hint: sec(k)?.hint || null,
        set_at: sec(k)?.at || null, set_by: sec(k) ? 'Hamza' : null, check: { status: sec(k) ? 'ok' : 'unknown', detail: k === 'system_user_token' && sec(k) ? 'Never expires · 8 permissions' : null, expires_at: null } })),
      app: { app_id: meta.app_id, page: meta.page, ad_account: meta.page ? { id: 'act_1207154818311419', name: null } : null, instagram: null, webhook_url: 'http://127.0.0.1/api/meta/webhook', webhook_verified_at: meta.verified },
      forms: meta.forms,
      leads: { last_webhook_at: null, last_poll_at: null, caught_by_poll_24h: 0, last_test: { at: at(0, '09:02'), fields: ['name', 'phone', 'email', 'postcode'] }, held: 0, waiting: 0, opener: 'sheet' },
      capi: { enabled: meta.settings.meta_capi_enabled, dataset_id: meta.settings.meta_capi_dataset_id, token_set: !!sec('capi_token'), events: ['Signed up', 'Details complete', 'Not interested', 'Wrong number', 'Booked'],
        last_sent_at: null, last_error: null, waiting: 0, dead: 0, sent_24h: 0, backfill: meta.settings.meta_capi_enabled ? 'running' : null, last_test: meta.last_test },
      settings: { ...meta.settings }, version: meta.version,
    };
  };
  function metaRoute(method, path, body, u) {
    if (u.role !== 'owner') return problem(403, 'forbidden', 'Owner only.');
    const needReauth = () => Date.now() > state.reauthUntil;
    const sk = path.match(/^\/api\/meta\/secrets\/([a-z_]+)$/);
    if (path === '/api/meta/status' && method === 'GET') return ok(metaStatus());
    if (path === '/api/meta/discover') {
      meta.page = { id: '900000000000101', name: 'Kirkcaldy Dental & Implant Center' };
      if (!meta.forms.length) meta.forms = [{ id: '3049644222050365', name: 'Waiting list form', status: 'ACTIVE', mode: 'ignored', new: true, last_lead_at: null },
        { id: '900000000000201', name: 'TEST – Lead Desk (do not use)', status: 'ACTIVE', mode: 'ignored', new: true, last_lead_at: null }];
      return ok({ page: meta.page, forms: meta.forms, ad_account: { id: 'act_1207154818311419' }, instagram: null, hidden: { pages: 1, ad_accounts: 1, instagram: 0 } });
    }
    if (path === '/api/meta/check') return ok({ status: metaStatus() });
    if (path === '/api/meta/capi/test') {
      if (!meta.secrets.capi_token) return problem(422, 'not_allowed_now', 'Paste the Conversions API token first.');
      meta.last_test = { at: iso(), result: 'received:1' };
      return ok({ received: 1, at: iso() });
    }
    if (needReauth()) return problem(403, 'reauth_required', 'Enter your password or code to carry on.');
    if (sk && method === 'PUT') {
      const v = String(body.value || '');
      if (v.length < 16) return problem(400, 'validation_failed', 'Paste the whole key, with nothing else.', { fields: { value: 'Paste the whole key, with nothing else.' } });
      meta.secrets[sk[1]] = { hint: '…' + v.slice(-4), at: iso() };
      if (sk[1] === 'system_user_token') meta.secrets.page_token = { hint: '…page', at: iso() };
      meta.writes.push(sk[1]); meta.version++;
      return ok({ key: sk[1], set: true, hint: meta.secrets[sk[1]].hint, set_at: iso(), check: { status: 'ok', detail: null, expires_at: null } });
    }
    if (sk && method === 'DELETE') { meta.secrets[sk[1]] = null; meta.version++; return { status: 204 }; }
    if (path === '/api/meta/verify-token') { meta.secrets.verify_token = { hint: '…', at: iso() }; meta.verified = iso(); meta.version++; return ok({ verify_token: 'f00d'.repeat(16), webhook_url: 'http://127.0.0.1/api/meta/webhook' }); }
    if (body.version !== undefined && body.version !== meta.version) return problem(409, 'version_conflict', 'Someone just changed the Meta connection. Reload.', { current: metaStatus() });
    if (path === '/api/meta/assets' && method === 'PUT') {
      meta.app_id = body.app_id;
      for (const f of body.forms || []) { const x = meta.forms.find((y) => y.id === f.id); if (x) { x.mode = f.mode; x.new = false; } }
      meta.version++;
      return ok({ status: metaStatus() });
    }
    if (path === '/api/meta/subscribe') { meta.subscribed = true; meta.version++; return ok({ subscribed_fields: ['leadgen'] }); }
    if (path === '/api/meta/settings' && method === 'PATCH') {
      const { version, ...changes } = body;
      if (changes.meta_capi_enabled === true && !meta.secrets.capi_token) return problem(422, 'not_allowed_now', 'Paste the Conversions API token first.');
      if (changes.meta_opener_by_sheet === false) return problem(422, 'not_allowed_now', 'The welcome text and email stay with the sign-up sheet until they have a new home (decision H2).');
      Object.assign(meta.settings, changes); meta.version++;
      return ok({ settings: { ...meta.settings }, version: meta.version });
    }
    return problem(501, 'not_implemented', `Mock has no ${method} ${path}`);
  }

  function meBody() {
    const u = me();
    return {
      user: { id: u.id, name: u.name, role: u.role, email: u.email, totp_enabled: u.totp, sign_in_method: u.link ? 'link' : 'password', rules_ack_at: state.rulesAck[u.email], practice_card_dismissed_at: state.practiceDismissed[u.email] || null },
      permissions: u.role === 'owner' ? OWNER_PERMS : RECEPTION_PERMS,
      session: { state: state.idle ? 'idle_locked' : state.sessionState, kind: state.kind, idle_lock: state.kind !== 'device', csrf: state.csrf, expires_at: iso(state.kind === 'device' ? 90 * DAY : 12 * HOUR), idle_minutes: 30, is_clinic_device: state.clinicDevice, reauth_until: null, ...(state.kind === 'device' ? { device_idle_days: 30 } : {}) },
      server_time: iso(), practice: { mode: 'waiting_list', calling: state.calling, last_callback_time: '20:45', claude_paused: false },
    };
  }

  /** Playwright route handler for **\/api/**. */
  async function handle(r) {
    const req = r.request();
    const url = new URL(req.url());
    const method = req.method();
    const headers = req.headers();
    let body = {};
    try { body = req.postData() ? JSON.parse(req.postData()) : {}; } catch { body = {}; }
    const entry = { method, path: url.pathname, background: headers['x-kd-background'] === '1', csrf: headers['x-csrf-token'] || null };
    state.log.push(entry);
    const unsafe = !['GET', 'HEAD'].includes(method);
    const noCsrf = ['/api/auth/login'].includes(url.pathname) || url.pathname.startsWith('/api/invite/');
    if (url.pathname.endsWith('/slowtoken')) await new Promise((res) => setTimeout(res, 900)); // "Checking your link…" is visible
    let res;
    if (unsafe && !noCsrf && state.email && headers['x-csrf-token'] !== state.csrf) { state.csrfFailures++; res = problem(403, 'csrf_failed', 'Security check failed. Reload the page.'); }
    else if (unsafe && req.postData() && !(headers['content-type'] || '').includes('application/json')) res = problem(415, 'unsupported_media_type', 'JSON only.');
    else res = route(method, url.pathname, url.searchParams, body, headers);
    const h = { 'Cache-Control': 'no-store', 'X-Request-Id': 'mock' };
    if (res.status === 204) return r.fulfill({ status: 204, headers: h, body: '' });
    const text = JSON.stringify(res.body);
    if (res.problem) return r.fulfill({ status: res.status, headers: { ...h, 'Content-Type': 'application/problem+json' }, body: text });
    if (method === 'GET') {
      let hash = 0; for (let i = 0; i < text.length; i++) hash = (hash * 31 + text.charCodeAt(i)) | 0;
      const etag = `"${(hash >>> 0).toString(16)}"`;
      if (headers['if-none-match'] === etag) { state.etagHits++; return r.fulfill({ status: 304, headers: { ...h, ETag: etag }, body: '' }); }
      h.ETag = etag;
    }
    return r.fulfill({ status: res.status, headers: { ...h, 'Content-Type': 'application/json' }, body: text });
  }
  return { state, handle, ids: { morag: id(1), ewan: id(2), fiona: id(3), isla: id(4), shona: id(5), callum: id(6), derek: id(7), practice: id(8) }, leads, users };
}
