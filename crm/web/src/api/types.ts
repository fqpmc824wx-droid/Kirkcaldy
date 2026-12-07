// Types for every shape in CONTRACT.md §5–§11 (staff API). Keep in step with the contract.
// Times are ISO-8601 UTC strings ("2026-11-16T09:31:00.000Z"); dates are "YYYY-MM-DD".

export type Iso = string;
export type Id = string; // public ULID

// ------------------------------------------------------------ §5.1 enums
export type Stage = 'new' | 'awaiting' | 'tocall' | 'callback' | 'complete' | 'booked' | 'lost';
export type NextStepType = 'ring' | 'callback' | 'whatsapp' | 'email' | 'check_reply' | 'none';
export type Band = 'A' | 'B' | 'C';
export type Source =
  | 'facebook' | 'instagram' | 'website' | 'banner' | 'leaflet' | 'fbgroups'
  | 'phone' | 'walk_in' | 'word_of_mouth' | 'other';
export type PhoneType = 'mobile' | 'landline' | 'invalid' | 'unknown';
export type PhoneStatus = 'ok' | 'wrong' | 'unknown';
export type EmailStatus = 'ok' | 'bounced' | 'none';
export type DentallyStatus = 'not_yet' | 'pending' | 'in_dentally' | 'error';
export type Outcome =
  | 'no_answer' | 'voicemail' | 'callback' | 'got_details' | 'wrong_number' | 'not_interested'
  | 'prefers_messages' | 'skip' | 'ask_hamza' | 'stop';
export type LostReason =
  | 'has_dentist' | 'moved_away' | 'too_far' | 'by_mistake' | 'doesnt_want_to_wait' | 'other'
  | 'couldnt_reach' | 'duplicate';
export type SkipReason = 'not_now' | 'line_busy' | 'needs_hamza' | 'language_hearing' | 'other';
export type StopChannel = 'all' | 'call' | 'whatsapp' | 'email';
export type StopHow = 'phone' | 'whatsapp' | 'email' | 'in_person';
export type FlagKind =
  | 'ask_hamza' | 'reply_to_check' | 'dentally_error' | 'missed_callback' | 'not_reached' | 'cant_reach'
  | 'duplicate' | 'details_differ' | 'stop_undo_request' | 'claude_down' | 'retention_review'
  | 'login_lockout' | 'outbox_failed' | 'audit_broken' | 'meta_down' | 'new_device' | 'unreadable';
export type ListKey =
  | 'ring-today' | 'callbacks-today' | 'missing-dob' | 'address-to-fix' | 'family-to-get' | 'three-no-answers' | 'wrong-number'
  | 'replies' | 'stuck' | 'dentally-errors' | 'going-in' | 'not-reached' | 'cant-reach' | 'duplicates'
  | 'asked-private' | 'stopped' | 'not-going-ahead' | 'finish-these';
export type QuestionKey =
  | 'Q_NHS' | 'Q_PRIVATE' | 'Q_OPEN' | 'Q_WHERE' | 'Q_REGISTER' | 'Q_FAMILY' | 'Q_LEAVE' | 'Q_NUMBER' | 'Q_OTHER' | 'Q_DELETE';
export type WhatsAppKey = 'W1' | 'W2' | 'W3' | 'W3B' | 'W4' | 'W5' | 'W6';
export type EmailKey = 'E1' | 'E2' | 'E3';
export type Role = 'owner' | 'reception';
export type SessionState = 'mfa_pending' | 'totp_setup' | 'active' | 'idle_locked';
export type ActivityKind =
  | 'call_out' | 'call_in' | 'whatsapp' | 'email' | 'text' | 'note' | 'details' | 'stage' | 'next_step'
  | 'stop' | 'reply' | 'claude' | 'system' | 'question';

// ------------------------------------------------------------ §5.2–§5.11 shared objects
export interface CallingStatus {
  open: boolean; start: string; end: string; closes_at: Iso | null; opens_at: Iso | null;
  minutes_left: number | null; warn: boolean;
  /** V1.2 C1: true while calls have no time limit (call_hours = '0'): the pill reads "Calls: any time". */
  any_time?: boolean;
}
export interface UserRef { id: Id; name: string; initials: string }
export interface Actor { type: 'user' | 'claude' | 'system' | 'patient'; name: string; user_id: Id | null }
export type NextStepStatus = 'due' | 'soon' | 'late' | 'missed' | 'later';
export interface NextStep {
  type: NextStepType; at: Iso | null; band: Band | null; note: string | null; said: string | null;
  assigned_to: UserRef | null; booked_by: UserRef | null; status: NextStepStatus; label: string;
}
export type NeedKind = 'dob' | 'address' | 'name_and_dob' | 'family';
export interface Need { person_id: Id | null; first_name: string | null; need: NeedKind; count?: number }
export interface LockInfo { user: UserRef; since: Iso; mine: boolean }
export interface StopFlags { all: boolean; call: boolean; whatsapp: boolean; email: boolean }
export interface LeadRow {
  id: Id; name: string; first_name: string; initials: string;
  age: number | null; household_size: number; family_badge: number;
  phone: string | null; phone_e164?: string | null; phone_type: PhoneType; phone_status: PhoneStatus;
  postcode: string | null;
  stage: Stage; stage_days: number;
  needs: Need[];
  dentally: DentallyStatus[];
  next_step: NextStep | null;
  owner: UserRef | null;
  lock: LockInfo | null;
  stop: StopFlags;
  source: Source; ad_name: string | null; signed_up_at: Iso;
  claude_will: { text: string; at: Iso } | null;
  tries: { today: number; since_reached: number; bands_tried: Band[] };
  is_practice: boolean;
  /** Calls redesign (add-only): "Call-back 17:30", "Evening" (the band the next try aims at), or null. */
  best_time?: string | null;
  /** 0026 (V1.2 B9): "Hold – don't call" is on (older servers leave it out). */
  hold?: boolean;
  version: number;
}
export interface Person {
  id: Id; role: 'main' | 'member'; first_name: string | null; last_name: string | null;
  age: number | null; is_child: boolean; birth_year: number | null;
  dob_masked: string | null; has_dob: boolean;
  address_masked: string | null; has_address: boolean; postcode: string | null;
  needs: Array<'dob' | 'address' | 'name' | 'name_and_dob'>;
  dentally: { status: DentallyStatus; patient_id: string | null; error: string | null; synced_at: Iso | null; expected_at: Iso | null; /** V1.2 E7: the patient in Dentally */ url?: string | null };
  details_source: string | null; confirmed_read_back: boolean;
  details_taken: { by: UserRef; at: Iso } | null;
  version: number;
  /** 0020: family members only. phone is their own number (null = same as the main person, or none). */
  relationship?: Relationship | null; phone_same?: boolean | null; phone?: string | null;
}
export type Relationship = 'partner' | 'child' | 'parent' | 'sibling' | 'other';
export interface OpenQuestion { id: Id; at: Iso; text: string; from: string; ask_hamza: boolean }
export interface Activity {
  id: Id; at: Iso; actor: Actor; kind: ActivityKind; outcome: string | null; band: Band | null;
  template_key: string | null; number_used: 'main' | 'alt' | null; text: string | null;
  label: string; claude: boolean; undone: boolean; undo_until: Iso | null; meta: Record<string, unknown>;
  /** V1.2 E1, owner only: an imported note with other-practice / group / NHS wording (kept behind a toggle). */
  old_tracker?: boolean;
}
export interface FlagAction { key: string; label: string; primary?: boolean }
export interface Flag {
  id: Id; kind: FlagKind; lead: { id: Id; name: string; initials: string } | null; person_id: Id | null;
  created_at: Iso; created_by: Actor; text: string;
  suggested: { kind: string; at?: Iso; [k: string]: unknown } | null; assignee: 'owner' | 'anyone';
  actions: FlagAction[]; resolved_at: Iso | null; version: number;
}
export interface WhyNow { tier: 'T1' | 'T2' | 'T3' | 'T4' | 'T5'; text: string; late: boolean }
export interface ClaudeInfo {
  first_email_sent_at: Iso | null; text_sent_at: Iso | null; text_skip: boolean; text_hold_until: Iso | null;
  text_state: 'used' | 'held' | 'queued' | 'skipped' | 'not_applicable'; text_label: string;
  will: Array<{ action: string; template_key: string | null; at: Iso | null; label: string }>;
}

// ------------------------------------------------------------ §6 auth and account
export interface MeUser {
  id: Id; name: string; role: Role; email?: string; totp_enabled?: boolean; sign_in_method?: SignInMethod;
  rules_ack_at?: Iso | null; practice_card_dismissed_at?: Iso | null;
}
export interface MeSession {
  state: SessionState; csrf: string; expires_at: Iso; idle_minutes: number;
  /** device = signed in with a one-tap link (CONTRACT §2.2): never idle-locked, never re-authed */
  kind?: 'password' | 'device'; idle_lock?: boolean; device_idle_days?: number;
  is_clinic_device?: boolean | null; reauth_until?: Iso | null;
}
export interface Me {
  user: MeUser;
  permissions?: string[];
  session: MeSession;
  server_time: Iso;
  practice?: { mode: 'waiting_list' | 'booking'; calling: CallingStatus; last_callback_time: string; claude_paused: boolean };
}
export interface AuthResult { state: SessionState; csrf: string; me?: Me }
export type SignInMethod = 'password' | 'link';
export interface InviteInfo {
  purpose: 'invite' | 'reset' | 'device'; name: string; email?: string; expires_at: Iso; password_rules?: { min_length: number };
  device_days?: number; here?: 'you' | 'someone_else' | null; here_name?: string;
}
export interface TotpSetup { secret: string; otpauth_uri: string; qr_svg_data_uri: string }
export interface SessionInfo {
  id: number | string; current: boolean; created_at: Iso; last_seen_at: Iso | null; ip: string | null;
  device: string; is_clinic_device: boolean | null; is_handset: boolean;
  kind?: 'password' | 'device'; expires_at?: Iso; last_active_at?: Iso | null;
}

// ------------------------------------------------------------ §7 team, settings, audit, Claude admin
export interface UserAdmin {
  id: Id; name: string; email: string; role: Role; active: boolean; has_password: boolean; totp_enabled: boolean;
  locked_until: Iso | null; last_login_at: Iso | null; last_seen_at: Iso | null; rules_ack_at: Iso | null;
  version: number; open_link: { purpose: LinkPurpose; expires_at: Iso } | null;
  sign_in_method?: SignInMethod; devices?: number;
}
export type LinkPurpose = 'invite' | 'reset' | 'device';
export interface LinkInfo { url: string; purpose: LinkPurpose; expires_at: Iso; /** device links only */ device_days?: number; device_idle_days?: number }
export interface ShiftPattern { weekday: number; start: string; end: string }
export interface ShiftRow { user_id: Id; name: string; patterns: ShiftPattern[] }
export interface SettingsResponse { settings: Record<string, unknown>; editable: string[] }
export interface Rule { key: string; name: string; enabled: boolean; locked: boolean; runs: string; params: unknown }
export interface AuditItem {
  seq: number; at: Iso; who: string; actor_type: string; action: string; entity: string; entity_id: string | null;
  changes: Array<{ field: string; before?: unknown; after?: unknown; hidden?: boolean }>; reason: string | null;
}
export interface AuditPage { items: AuditItem[]; next_before: number | null; head: { seq: number; hash: string } }
export interface AuditVerify { ok: boolean; checked: number; head_seq: number; head_hash: string; broken_at: number | null; problem: string | null }
export interface Run {
  id: Id; started_at: Iso; finished_at: Iso | null; next_expected_at: Iso | null;
  status: 'running' | 'ok' | 'errors' | 'failed'; counts: Record<string, number>; errors: unknown[]; error_count: number;
}
export interface ClaudeStatus { heartbeat: 'ok' | 'late' | 'never'; last_run: Run | null; next_expected_at: Iso | null; paused: boolean; runs: Run[] }
export interface ApiToken {
  id: Id; name: string; kind: string; hint: string; scopes: Array<{ scope: string; expires_at: Iso | null; active: boolean }>;
  created_at: Iso; last_used_at: Iso | null; revoked_at: Iso | null;
}

// ------------------------------------------------------------ §8 home screens
export interface Shell {
  server_time: Iso; calling: CallingStatus;
  claude: { heartbeat: 'ok' | 'late' | 'never'; last_run_at: Iso | null; text: string };
  counts: { ring_next: number; follow_ups: number; callbacks_due?: number; replies: number; needs_you?: number; my_callbacks_today?: number; categories?: CallCategoryCounts };
  banners: Array<{ kind: 'shift_end' | 'quiet_hours' | 'offline_hint'; text: string }>;
}
export interface MyDay {
  dialled: number; reached: number; details_people: number; callbacks: { kept: number; due: number };
  whatsapps: number; emails: number; notes: number; outcome_no_dial: number; skips: number;
}
export interface ListCount { key: ListKey; label: string; count: number; owner_only?: boolean }
export interface CallbackToday {
  at: Iso; lead: LeadRow; booked_by: UserRef | null; assigned_to: UserRef | null;
  status: 'due' | 'late' | 'after_shift' | 'theirs' | string; note: string | null;
}
export interface Today {
  date_label: string; greeting_name: string; calling: CallingStatus;
  ring_next: { count: number; first_up: { lead_id: Id; name: string; why: string } | null; closed_text: string | null };
  tiles: Array<{ key: string; label: string; count: number; alert: boolean }>;
  finish_these: Array<{ lead: LeadRow; dial_id: Id; rang_at: Iso }>;
  callbacks_today: CallbackToday[];
  /** V1.2 C6: call-backs from an earlier day still waiting (status 'missed'), oldest first. */
  missed_callbacks?: CallbackToday[];
  lists: ListCount[];
  my_day: MyDay;
  claude_line: string | null;
  needs_you?: Flag[];
  practice_card: boolean;
  sunday_text: string | null;
  shift_banner: string | null;
  empty_text: string | null;
}
export interface KpiTile {
  key: 'signups_today' | 'cost_per_complete' | 'people_complete' | 'reply_time' | string;
  value: number | string | null; unit: string | null; label: string; sub: string | null;
  compare: { delta: number; better: boolean; text: string } | null;
  link: { list?: ListKey; q?: string; header?: string } | null;
}
export interface TeamNow {
  user: UserRef; status: 'on_call' | 'active' | 'idle'; since: Iso | null; dialled: number; reached: number;
  details: number; callbacks: { kept: number; due: number }; overdue: number;
}
export interface Overview {
  date_label: string; updated_at: Iso; calling: CallingStatus;
  claude: { heartbeat: 'ok' | 'late' | 'never'; last_run_at: Iso | null; text: string };
  tiles: KpiTile[]; needs_you: Flag[]; needs_you_total?: number; team_now: TeamNow[];
  queue: { to_ring: number; estimate_minutes: number | null; shift_left_minutes: number | null; shifts_set?: boolean; text: string };
  by_source: null | Array<{ label: string; count: number }>;
}
export interface TeamDay {
  day: string;
  people: Array<{
    user: UserRef; first_action_at: Iso | null; last_action_at: Iso | null; rota: string | null;
    dialled: number; reached: number; reach_pct: number | null; details_people: number; family_added: number;
    whatsapps: number; emails: number; notes: number; replies_handled: number;
    callbacks: { kept: number; due: number; missed: Array<{ initials: string; at: Iso }> };
    overdue: number; dialled_no_outcome: number; outcome_no_dial: number;
    skips: { total: number; by_reason: Record<string, number> }; sensitive_views: number; calls_per_hour: Record<string, number>;
  }>;
  claude: { runs: number; ok: number; added: number; into_dentally: number; texts: number; emails: number };
}

// ------------------------------------------------------------ §9 people and the person page
export interface PeoplePage { header: string; total: number; people_total: number; stopped_hidden?: number; /** V1.2 B8: everyone on the list, unfiltered. */ everyone?: number; page: number; per_page: number; rows: LeadRow[] }
export interface SearchResult {
  q: string; kind: 'digits' | 'text'; rows: LeadRow[];
  add_prefill: { phone?: string; name?: string } | null; empty_text?: string;
}
export interface LeadDetailLead extends LeadRow {
  email: string | null; email_status: EmailStatus; whatsapp_ok: boolean; preferred_channel: 'call' | 'whatsapp' | 'email' | null;
  alt_contact: { name: string; phone: string; phone_e164?: string } | null;
  allowed: { call: boolean; whatsapp: boolean; email: boolean; reasons: { call: string | null; whatsapp: string | null; email: string | null } };
  form: { people: number | null; who_for: 'adult' | 'child' | 'family' | null; registered_elsewhere: 'yes' | 'no' | 'not_sure' | null };
  family_closed: boolean; placeholders: number; household_complete: boolean; family_asked?: boolean | null;
  consent: { source: string; at: Iso | null; text_version: string | null; marketing_opt_in: boolean };
  attempts: { total: number; today: number; since_reached: number; bands_tried: Band[]; voicemail_left_at: Iso | null; reached_at: Iso | null; try_next: string | null };
  contact: { last_at: Iso | null; last_channel: string | null; last_by: Actor | null; cooloff_until: Iso | null };
  claude: ClaudeInfo;
  stop_detail: { channels: StopChannel[]; reason: string | null; how: string | null; by: Actor | null; at: Iso } | null;
  lost: { reason: LostReason; note: string | null; at: Iso } | null;
  tags: Array<{ key: string; label: string }>;
  background_notes: string | null;
  /** 0016, staff only: "Also a patient at …". Shown on the Calls card only when set; never said to the person. */
  other_practice?: string | null;
  /** 0025 (V1.2 F1): what they've told us, one line per channel they used (older servers leave it out). */
  told_us?: ToldUs;
  /** 0025 (V1.2 F3): the old tracker's checks the Lead Desk can't work out itself ("CONFIRM NAME (could be …)"). */
  tracker_checks?: string[];
  /** 0026 (V1.2 B9): why and since when they are on hold, or null. */
  hold_detail?: { reason: string | null; at: Iso; by: Actor } | null;
  /** V1.2 E1, owner only: the earlier-notes lines reception never sees. */
  background_notes_old?: string | null;
  /** V1.2 E2: questions they asked that nobody has answered yet, newest first. */
  open_questions?: OpenQuestion[];
  /** V1.2 E3: what they typed on the form; people = the real number (not capped at 4). */
  form_answers?: { fields: Array<{ label: string; value: string }>; people: number | null } | null;
  /** V1.2 E5: one hint per empty family slot ("Son, 9"), null = name needed. */
  family_slots?: Array<string | null>;
  duplicates: Array<{ id: Id; name: string; why: string; source: Source; signed_up_at: Iso }>;
  sign_up: { at: Iso; source: Source; ad_name: string | null };
  /** §9.4 / §9.22: the "Send a text" panel (staff texts go through Claude and Dentally). */
  texts: TextsPanel;
}
export type ToldUsChannel = 'whatsapp' | 'messenger' | 'text' | 'email' | 'call';
export interface ToldUs {
  lines: Array<{ channel: ToldUsChannel; label: string; text: string; updated_at: Iso | null; updated_by: Actor }>;
  updated_at: Iso | null; updated_by: Actor | null;
  /** No line, or nothing new for 2 days: the Calls card says to check the inboxes first (F2). */
  stale: boolean;
}
export interface StaffText {
  id: Id; status: 'waiting' | 'sending' | 'sent' | 'not_sent'; label: string; reason: string | null; body: string | null;
  template_key: string | null; by: Actor; at: Iso; sent_at: Iso | null; override: boolean; can_cancel: boolean;
}
export interface TextsPanel {
  allowed: boolean; blocked: { code: string; text: string } | null; can_override: boolean; practice: boolean;
  cap: number; sent: number; waiting: number; /** V1.2 B5: texts sent before the Lead Desk (the old tracker). */ earlier?: number; window: { open: boolean; start: string; end: string }; paused: boolean;
  templates: Array<{ key: string; name: string; body: string }>; items: StaffText[];
}
export interface TextResult { text: StaffText | null; practice_text?: string; texts: TextsPanel }
/** §9.23 GET /api/numbers (Numbers v1, both roles). */
export interface Numbers {
  signups: number; people: number; details_pct: number; calls_7d: number;
  by_day: Array<{ date: string; label: string; n: number }>; stages: Array<{ key: Stage; label: string; n: number }>;
  sources: Array<{ key: string; label: string; n: number }>; callers: Array<{ name: string; n: number }>;
  outcomes: Array<{ key: string; label: string; n: number }>;
  // v2 (redesign, design-mocks/08-numbers; add-only)
  range?: NumbersRange; date_label?: string; example?: boolean; money?: boolean;
  /** V1.2 C7: £ columns only once ad spend data exists; sign-up forms today (the same count as the owner's tile). */
  spend_known?: boolean; signups_today?: number;
  targets?: NumbersTargets;
  kpis?: NumbersKpi[];
  calls_range?: {
    made: number; made_target: number | null; made_status: TargetStatus; answered: number; answered_pct: number | null; no_answer: number;
    details: number; details_target: number | null; details_status: TargetStatus; family: number; by_caller: Array<{ name: string; n: number }>;
  };
  daily_new?: Array<{ date: string; label: string; n: number }>;
  ads?: Array<{ key: string; source: Source; name: string; ad_id: string | null; signups: number; people: number; complete: number;
    spend_pence: number | null; per_signup_pence: number | null; per_complete_pence: number | null }>;
  dropouts?: Array<{ key: 'no_dob_7d' | 'not_reached_3' | 'stop_or_not' | 'wrong_no_email'; label: string; n: number; list: string }>;
}
export type NumbersRange = 'today' | 'week' | 'month' | 'all';
export type TargetStatus = 'on' | 'close' | 'behind' | 'none';
export interface NumbersTargets { patients_day: number | null; complete_pct: number | null; calls_day: number | null; details_day: number | null; goal_total: number | null; goal_date: string | null }
export interface NumbersKpi {
  key: 'patients' | 'complete' | 'family' | 'projected'; value: number | null; target: number | null; status: TargetStatus;
  today?: number; complete?: number; people?: number; to_target?: number | null; per_family?: number | null; goal_date?: string | null; pace_per_day?: number;
}
export type BannerKind = 'stop' | 'lock' | 'cooloff' | 'claude_will' | 'duplicate' | 'wrong_number' | 'quiet_hours';
export interface LeadBanner { kind: BannerKind; text: string; actions?: Array<{ key: string; label: string }> }
export interface LeadDetail {
  lead: LeadDetailLead; persons: Person[]; flags: Flag[]; banners: LeadBanner[];
  history: Activity[]; history_next: string | null;
}
export interface DetailsPerson {
  id?: Id | null; role: 'main' | 'member'; first_name?: string; last_name?: string; dob?: string;
  address_line1?: string; postcode?: string; duplicate_ack?: Id;
  relationship?: Relationship | null; phone_same?: boolean; phone?: string | null;
}
export interface DetailsSave {
  version: number; persons: DetailsPerson[]; family_closed?: boolean; confirmed_read_back: boolean;
  source: 'call' | 'whatsapp' | 'email' | 'staff_form'; dial_id?: Id;
}
export interface DetailsResult {
  lead: LeadDetailLead; persons: Person[]; household_complete: boolean; stage: Stage; text_skipped: boolean;
  details_differ: Id[]; warnings: Array<{ person_index: number; code: 'outside_ky' | 'under_16_main' }>; next_step: NextStep | null;
  /** §15.2: for the 10-second Undo. */
  activity_id?: Id; undo_until?: Iso | null;
}
/** §15.2: stage moves and next-step changes are undoable for 10 s. */
export interface Undoable { activity_id?: Id; undo_until?: Iso | null }
export interface CallbackOption { label: string; at: Iso; assignee: UserRef | null; note?: string }
export interface CallbackOptions { quick: CallbackOption[]; check: { at: Iso; ok: boolean; reason?: string; message?: string; assignee: UserRef | null } | null }
export interface RevealResult { value: string; words?: string; reveal_until: Iso }
export interface BoardLane { stage: Stage; label: string; hint: string; count: number; stuck: number; oldest_days: number | null; folded: boolean; cards: LeadRow[] }
export interface Board { mode: 'waiting_list' | 'booking'; lanes: BoardLane[] }
export interface DuplicateMatch { id: Id; name: string; why: string; source: Source; signed_up_at: Iso; stage?: Stage; stopped?: boolean }
export interface PersonDuplicateMatch { person_id: Id; lead_id: Id; name: string; dob_display: string; lead_name: string }
export interface AddLead {
  name: string; phone?: string; email?: string; postcode?: string;
  source: 'phone' | 'walk_in' | 'leaflet' | 'banner' | 'word_of_mouth' | 'facebook' | 'website';
  who_for: 'adult' | 'family'; form_people: number; consent_waiting_list: true;
  consent_how: 'staff_phone' | 'staff_in_person'; marketing_opt_in: boolean;
  persons?: DetailsPerson[]; family_closed?: boolean; duplicate_ack?: Id;
}

// ------------------------------------------------------------ §10 Ring next
export interface QueueRow { lead: LeadRow; why_now: WhyNow }
/** Calls screen tabs (redesign, Dec 2026): grouped by what the person still needs, never by day. */
export type CallCategory = 'all' | 'dob' | 'address' | 'family' | 'anyone_else' | 'never_asked';
export type CallCategoryCounts = Record<CallCategory, number>;
export interface Queue {
  calling: CallingStatus; total: number; rows: QueueRow[]; hidden_count: number; closed_reason: null | 'outside_window' | 'sunday';
  category?: CallCategory; categories?: CallCategoryCounts; sort?: string;
}
export interface HiddenRow { lead: LeadRow; reason: string; text: string; back_at: Iso | null }
export interface Script {
  sections: Array<{ key: string; title: string; text: string }>;
  /** anyone_else: the one-question family call (S1F, then S5). */
  variant?: 'anyone_else' | null;
  show_family: boolean;
  voicemail: { key: 'V1' | 'V2'; text: string; allowed: boolean; left_at: Iso | null; struck_text?: string };
  answers: Array<{ key: QuestionKey; chip: string; text: string; also?: string }>;
  never_say: string;
}
export interface QueueCard {
  lead: LeadDetailLead; persons: Person[]; why_now: WhyNow; lock: { token: string; expires_at: Iso };
  position: number; total: number; history: Activity[]; script: Script; callback_options: CallbackOption[];
  offer_after: { no_answer: 'W1' | null; voicemail: 'W1' | null }; practice: boolean;
}
export interface ClaimResult { card: QueueCard | null; empty_text?: string }
export interface DialResult {
  dial_id: Id; started_at: Iso; lock_expires_at: Iso; tel_url?: string | null; practice_text?: string;
  /** §15.2: the same token, or a fresh one if the lock had lapsed. Keep using the returned one. */
  lock_token?: string;
  warnings: Array<{ code: string; text: string }>;
}
export interface OutcomeSave {
  outcome: Outcome; version: number; lock_token: string; dial_id?: Id | null; dial_source?: 'other_phone';
  /** V1.2 A10: seconds since Call was pressed on the Calls card (the real call length). */
  call_seconds?: number;
  extra?: Record<string, unknown>;
}
export interface OutcomeResult {
  lead: LeadRow; activity_id: Id; toast: string; undo_until: Iso | null;
  offer: { kind: 'whatsapp' | 'email'; template_key: string } | null;
  next_try: { at: Iso; band: Band } | null; flags: Flag[];
}

// ------------------------------------------------------------ §11 messages
export interface ComposeWarning { code: string; text: string; options?: string[] }
export interface WhatsAppCompose { message_id: Id; text: string; wa_url: string | null; practice_text?: string; warnings: ComposeWarning[] }
export interface EmailCompose { message_id: Id; to: string; subject: string; body: string; mailto_url: string | null; practice_text?: string; warnings?: Array<{ code: string; text: string; options?: string[] }> }
export interface Template {
  key: string; channel: string; name: string; use: string | null; subject: string | null; body: string;
  rendered: { subject: string | null; body: string } | null; status: 'approved'; approved_at: Iso | null; version: number;
}

// ------------------------------------------------------------ §17 the direct Meta link (Settings › Meta connection, owner)
export type MetaLight = 'ok' | 'warn' | 'down' | 'off';
export interface MetaArea { key: string; light: MetaLight; label: string; detail: string; fix?: string | null }
export interface MetaSecret {
  key: string; label: string; set: boolean; pasted: boolean; hint: string | null; set_at: string | null; set_by: string | null;
  check: { status: 'unknown' | 'ok' | 'warn' | 'invalid'; detail: string | null; expires_at: string | null };
}
export interface MetaForm { id: string; name: string; status: string; mode: 'live' | 'test' | 'ignored'; new: boolean; last_lead_at?: string | null }
export interface MetaStatus {
  graph_version: string; send_live_on_server: boolean;
  server: { curl: boolean; post_max_size: string; max_allowed_packet: number; finish_request: boolean; memory_limit: string };
  areas: MetaArea[]; secrets: MetaSecret[];
  app: { app_id: string | null; page: { id: string; name: string } | null; ad_account: { id: string; name: string | null } | null;
    instagram: { id: string; name: string | null } | null; webhook_url: string; webhook_verified_at: string | null };
  forms: MetaForm[];
  leads: { last_webhook_at: string | null; last_poll_at: string | null; caught_by_poll_24h: number; last_test: { at: string; fields: string[] } | null; held: number; waiting: number; opener: 'sheet' };
  capi: { enabled: boolean; dataset_id: string | null; token_set: boolean; events: string[]; last_sent_at: string | null; last_error: { at: string; code: string } | null;
    waiting: number; dead: number; sent_24h: number; backfill: 'running' | 'done' | null; last_test: { at: string; result: string } | null };
  settings: Record<string, unknown>; version: number;
}
export interface MetaDiscover {
  page: { id: string; name: string } | null; forms: MetaForm[]; ad_account: { id: string } | null; instagram: { id: string; username: string | null } | null;
  hidden: { pages: number; ad_accounts: number; instagram: number };
}
