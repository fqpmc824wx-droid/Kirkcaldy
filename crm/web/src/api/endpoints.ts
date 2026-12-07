// Every staff endpoint the front end calls, typed, by CONTRACT.md section number.
import { http, qs } from './client';
import type * as T from './types';

const bg = { background: true } as const;
const raw = { raw: true } as const;
const rd = { read: true } as const;
const e = encodeURIComponent;
/** Tells the shell (side menu counts, the Today card) that something it counts has just changed. */
const changed = <R,>(p: Promise<R>): Promise<R> => p.then((r) => { try { window.dispatchEvent(new Event('kd:changed')); } catch { /* no window */ } return r; });

export const api = {
  // §6 auth and account
  health: () => http.get<{ ok: boolean; version: string; installed: boolean; time: string }>('/api/health', raw),
  login: (email: string, password: string) => http.post<T.AuthResult>('/api/auth/login', { email, password }, raw),
  totp: (code: string) => http.post<T.AuthResult>('/api/auth/totp', { code }, raw),
  unlock: (password: string) => http.post<{ ok: boolean }>('/api/auth/unlock', { password }, raw),
  reauth: (body: { password: string } | { code: string }) => http.post<{ reauth_until: string }>('/api/auth/reauth', body, raw),
  // V1.2 D9: no write retries (a sign-out never hangs), with a time limit from signOut().
  logout: (signal?: AbortSignal) => http.post<void>('/api/auth/logout', undefined, { raw: true, read: true, signal }),
  inviteInfo: (token: string) => http.get<T.InviteInfo>(`/api/invite/${e(token)}`, raw),
  inviteAccept: (token: string, password: string) => http.post<T.AuthResult>(`/api/invite/${e(token)}`, { password }, raw),
  deviceAccept: (token: string) => http.post<T.AuthResult>(`/api/invite/${e(token)}`, { sign_in: true }, raw),
  me: () => http.get<T.Me>('/api/me', { background: true, raw: true }),
  touch: () => http.post<void>('/api/session/touch'),
  device: (is_clinic_device: boolean) => http.post<{ is_clinic_device: boolean }>('/api/session/device', { is_clinic_device }),
  totpSetup: () => http.post<T.TotpSetup>('/api/me/totp/setup'),
  totpEnable: (code: string) => http.post<T.AuthResult & { totp_enabled?: boolean; recovery_codes?: string[] }>('/api/me/totp/enable', { code }),
  totpDisable: (code: string) => http.post<{ totp_enabled: boolean }>('/api/me/totp/disable', { code }),
  password: (current: string, next: string) => http.post<{ ok: boolean; other_sessions_signed_out: boolean }>('/api/me/password', { current, new: next }),
  sessions: () => http.get<{ sessions: T.SessionInfo[] }>('/api/me/sessions'),
  revokeOthers: () => http.post<{ signed_out: number }>('/api/me/sessions/revoke-others'),
  rulesAck: () => http.post<{ rules_ack_at: string }>('/api/me/rules-ack'),
  practiceCard: () => http.post<{ practice_card_dismissed_at: string }>('/api/me/practice-card'),

  // §7 team, shifts, settings, audit, Claude admin
  users: () => http.get<{ users: T.UserAdmin[] }>('/api/users'),
  createUser: (b: { name: string; email: string; role: T.Role; sign_in_method: T.SignInMethod }) => http.post<{ user: T.UserAdmin; link: T.LinkInfo }>('/api/users', b),
  updateUser: (id: string, b: { version: number; name?: string; role?: T.Role; active?: boolean; sign_in_method?: T.SignInMethod }) => http.patch<{ user: T.UserAdmin }>(`/api/users/${e(id)}`, b),
  userLink: (id: string, purpose: T.LinkPurpose) => http.post<{ link: T.LinkInfo }>(`/api/users/${e(id)}/link`, { purpose }),
  userSessions: (id: string) => http.get<{ sessions: T.SessionInfo[] }>(`/api/users/${e(id)}/sessions`),
  userRevokeSession: (id: string, sid: string) => http.post<{ signed_out: number }>(`/api/users/${e(id)}/sessions/${e(sid)}/revoke`),
  userSignOutEverywhere: (id: string) => http.post<{ signed_out: number }>(`/api/users/${e(id)}/sign-out-everywhere`),
  userUnlock: (id: string) => http.post<{ user: T.UserAdmin }>(`/api/users/${e(id)}/unlock`),
  shifts: () => http.get<{ shifts: T.ShiftRow[] }>('/api/shifts'),
  putShifts: (userId: string, patterns: T.ShiftPattern[]) => http.put<{ shifts: T.ShiftRow[] }>(`/api/shifts/${e(userId)}`, { patterns }),
  settings: () => http.get<T.SettingsResponse>('/api/settings'),
  patchSettings: (b: Record<string, unknown>) => http.patch<T.SettingsResponse>('/api/settings', b),
  rules: () => http.get<{ rules: T.Rule[] }>('/api/rules'),
  audit: (before?: number | null, locks = false) => http.get<T.AuditPage>(`/api/audit${qs({ before: before ?? undefined, limit: 50, hide_locks: locks ? undefined : 1 })}`),
  auditVerify: () => http.get<T.AuditVerify>('/api/audit/verify'),
  claudeStatus: () => http.get<T.ClaudeStatus>('/api/claude/status', bg),
  claudePause: (paused: boolean) => http.post<{ paused: boolean }>('/api/claude/pause', { paused }),
  tokens: () => http.get<{ tokens: T.ApiToken[] }>('/api/claude/tokens'),
  rotateToken: (id: string) => http.post<{ token: string; details: T.ApiToken }>(`/api/claude/tokens/${e(id)}/rotate`),
  revokeToken: (id: string) => http.post<{ details: T.ApiToken }>(`/api/claude/tokens/${e(id)}/revoke`),

  // §8 home screens
  shell: () => http.get<T.Shell>('/api/shell', bg),
  today: (background = false) => http.get<T.Today>('/api/today', background ? bg : undefined),
  overview: (background = false) => http.get<T.Overview>('/api/overview', background ? bg : undefined),
  myDay: () => http.get<T.MyDay>('/api/my-day'),
  team: (day: 'today' | 'yesterday' = 'today') => http.get<T.TeamDay>(`/api/team${qs({ day })}`),
  lists: () => http.get<{ lists: T.ListCount[] }>('/api/lists'),
  flags: (p: { kind?: string; lead_id?: string } = {}) => http.get<{ flags: T.Flag[] }>(`/api/flags${qs({ open: 1, ...p })}`),
  resolveFlag: (id: string, b: { action: string; version: number; note?: string; at?: string }) =>
    http.post<{ flag: T.Flag; lead?: T.LeadRow }>(`/api/flags/${e(id)}/resolve`, b),

  // §9 people and the person page
  // Search text never goes in an address (B4): POST with a JSON body.
  people: (p: Record<string, string | number | undefined>) => p.q ? http.post<T.PeoplePage>('/api/people', p, rd) : http.get<T.PeoplePage>(`/api/people${qs(p)}`),
  search: (q: string) => http.post<T.SearchResult>('/api/search', { q }, rd),
  addLead: (b: T.AddLead) => http.post<{ lead: T.LeadRow }>('/api/leads', b),
  // V1.2 B2: Add someone's live duplicate check (POST: the number never goes in an address).
  duplicateCheck: (b: { phone?: string; email?: string }) => http.post<{ matches: T.DuplicateMatch[] }>('/api/duplicate-check', b, rd),
  lead: (id: string, background = false) => http.get<T.LeadDetail>(`/api/leads/${e(id)}`, background ? bg : undefined),
  leadHistoryBefore: (id: string, cursor: string) => http.get<T.LeadDetail>(`/api/leads/${e(id)}${qs({ before: cursor })}`),
  patchLead: (id: string, b: Record<string, unknown> & { version: number }) => http.patch<{ lead: T.LeadDetailLead }>(`/api/leads/${e(id)}`, b),
  setStage: (id: string, b: { stage: T.Stage; version: number; lost_reason?: T.LostReason; lost_note?: string; no_more_contact?: boolean }) =>
    http.post<{ lead: T.LeadDetailLead } & T.Undoable>(`/api/leads/${e(id)}/stage`, b),
  setNextStep: (id: string, b: { version: number; type: T.NextStepType; at?: string; band?: T.Band | null; note?: string; said?: string; user_id?: string }) =>
    http.put<{ lead: T.LeadDetailLead; assigned_to: T.UserRef | null; message?: string } & T.Undoable>(`/api/leads/${e(id)}/next-step`, b),
  callbackOptions: (leadId: string, at?: string) => http.get<T.CallbackOptions>(`/api/callback-options${qs({ lead_id: leadId, at })}`),
  reveal: (personId: string, field: 'dob' | 'address_line1', view_id: string) =>
    http.post<T.RevealResult>(`/api/persons/${e(personId)}/reveal`, { field, view_id }),
  saveDetails: (id: string, b: T.DetailsSave) => changed(http.post<T.DetailsResult>(`/api/leads/${e(id)}/details`, b)),
  /** §9.12: one person's details without logging a call outcome (Take details › Save only). */
  patchPerson: (id: string, b: { version: number; dob?: string; address_line1?: string; postcode?: string; source?: 'call'; confirmed_read_back?: boolean }) =>
    http.patch<{ person: T.Person; lead: T.LeadDetailLead }>(`/api/persons/${e(id)}`, b),
  addPerson: (id: string, b: { version: number; person: T.DetailsPerson }) => http.post<{ lead: T.LeadDetailLead; person: T.Person }>(`/api/leads/${e(id)}/persons`, b),
  stop: (id: string, b: { version: number; channels: T.StopChannel[]; how: T.StopHow; note?: string }) =>
    http.post<{ lead: T.LeadDetailLead; cancelled_outbox: number }>(`/api/leads/${e(id)}/stop`, b),
  unstop: (id: string, b: { version: number; channels: T.StopChannel[]; reason: string }) => http.post<{ lead: T.LeadDetailLead }>(`/api/leads/${e(id)}/unstop`, b),
  note: (id: string, text: string) => http.post<{ activity: T.Activity; flag?: T.Flag }>(`/api/leads/${e(id)}/notes`, { text }),
  question: (id: string, question_key: T.QuestionKey) =>
    http.post<{ answer: string; tag_added: string | null; opens: 'ask_hamza' | 'ask_hamza_erasure' | 'family' | null }>(`/api/leads/${e(id)}/questions`, { question_key }),
  answered: (id: string, qid: string) => http.post<{ lead: T.LeadDetailLead }>(`/api/leads/${e(id)}/questions/${e(qid)}/answered`, {}),
  addTag: (id: string, tag_key: string, version: number) => http.post<{ lead: T.LeadDetailLead }>(`/api/leads/${e(id)}/tags`, { tag_key, version }),
  removeTag: (id: string, tag_key: string, version: number) => http.del<{ lead: T.LeadDetailLead }>(`/api/leads/${e(id)}/tags/${e(tag_key)}${qs({ version })}`, { version }),
  askHamza: (id: string, note: string, erasure = false) => http.post<{ flag: T.Flag }>(`/api/leads/${e(id)}/ask-hamza`, { note, erasure }),
  familyAsked: (id: string, version: number, answer: 'no_one' | 'added') => http.post<{ lead: T.LeadDetailLead }>(`/api/leads/${e(id)}/family-asked`, { version, answer }),
  inboundCall: (id: string, b: { version: number; outcome: string; extra?: Record<string, unknown>; note?: string }) =>
    http.post<T.OutcomeResult>(`/api/leads/${e(id)}/inbound-call`, b),
  board: (p: Record<string, string | undefined> = {}) => http.get<T.Board>(`/api/board${qs(p)}`),

  // §10 Ring next
  queue: (category?: T.CallCategory, find: Record<string, string> = {}) => http.get<T.Queue>(`/api/queue${qs({ category: category && category !== 'all' ? category : undefined, ...find })}`, bg),
  queueHidden: () => http.get<{ rows: T.HiddenRow[] }>('/api/queue/hidden'),
  claim: (b: { lead_id?: string; practice?: boolean; category?: T.CallCategory } & Record<string, unknown> = {}) => http.post<T.ClaimResult>('/api/queue/claim', b),
  renewLock: (leadId: string, lock_token: string) => http.post<{ expires_at: string }>(`/api/locks/${e(leadId)}/renew`, { lock_token }, bg),
  releaseLock: (leadId: string, lock_token: string) => http.post<void>(`/api/locks/${e(leadId)}/release`, { lock_token }),
  breakLock: (leadId: string, reason?: string) => http.post<{ broken: boolean }>(`/api/locks/${e(leadId)}/break`, { reason }),
  dial: (b: { lead_id: string; lock_token: string; number: 'main' | 'alt'; source: 'tool_phone' | 'tool_laptop' | 'handset' }) =>
    http.post<T.DialResult>('/api/dials', b),
  dialReturned: (id: string, returned_at: string) => http.post<{ away_seconds: number; label: string }>(`/api/dials/${e(id)}/returned`, { returned_at }),
  dialAbandon: (id: string) => http.post<void>(`/api/dials/${e(id)}/abandon`),
  outcome: (leadId: string, b: T.OutcomeSave) => changed(http.post<T.OutcomeResult>(`/api/leads/${e(leadId)}/outcome`, b)),
  finishThese: () => http.get<{ rows: Array<{ lead: T.LeadRow; dial_id: string; rang_at: string }> }>('/api/finish-these'),
  undo: (activityId: string) => changed(http.post<{ lead: T.LeadRow; toast: string }>(`/api/activity/${e(activityId)}/undo`)),

  // §9.22 staff texts: queued here, sent by Claude through Dentally 08:00–21:00 (the server sends nothing itself)
  sendText: (id: string, b: { template_key?: string; body: string; override?: boolean }) => http.post<T.TextResult>(`/api/leads/${e(id)}/texts`, b),
  cancelText: (textId: string) => http.post<{ text: T.StaffText; texts: T.TextsPanel }>(`/api/texts/${e(textId)}/cancel`),
  numbers: (range?: T.NumbersRange) => http.get<T.Numbers>(`/api/numbers${range ? `?range=${range}` : ''}`),

  // §11 messages, templates and script (WhatsApp and email open on the device)
  whatsapp: (id: string, b: { template_key: T.WhatsAppKey; number: 'main' | 'alt'; answer_key?: T.QuestionKey }) =>
    http.post<T.WhatsAppCompose>(`/api/leads/${e(id)}/whatsapp`, b),
  email: (id: string, template_key: T.EmailKey) => http.post<T.EmailCompose>(`/api/leads/${e(id)}/email`, { template_key }),
  confirmMessage: (messageId: string, b: { result: 'sent' | 'not_sent' | 'not_on_whatsapp'; cancel_claude_email?: boolean }) =>
    http.post<{ lead: T.LeadRow; activity?: T.Activity }>(`/api/messages/${e(messageId)}/confirm`, b),
  templates: (p: { channel?: string; lead_id?: string } = {}) => http.get<{ templates: T.Template[] }>(`/api/templates${qs(p)}`),
  script: (leadId?: string) => http.get<T.Script>(`/api/script${qs({ lead_id: leadId })}`),
  practiceReset: () => http.post<{ lead_id: string }>('/api/practice/reset'),
};
