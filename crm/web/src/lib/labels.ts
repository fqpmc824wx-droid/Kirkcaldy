// UI labels for the contract enums (CONTRACT.md §5.1). Labels come from here, never from enum values.
import type { Band, LostReason, NextStepType, SkipReason, Source, Stage, StopChannel, StopHow } from '../api/types';

export const STAGE: Record<Stage, string> = {
  new: 'New', awaiting: 'Waiting for reply', tocall: 'To call', callback: 'Call back',
  complete: 'On the list', booked: 'Booked in', lost: 'Not going ahead',
};
export const STAGE_HINT: Record<Stage, string> = {
  new: 'signed up, nobody yet', awaiting: 'we asked for details', tocall: 'no reply, give a ring',
  callback: 'asked for a set time', complete: 'details complete', booked: 'appointment made (after we open)',
  lost: 'not interested, moved away or duplicate',
};
export const BAND: Record<Band, string> = { A: 'Morning', B: 'Afternoon', C: 'Evening' };
export const BAND_SHORT: Record<Band, string> = { A: 'am', B: 'pm', C: 'eve' };
export const SOURCE: Record<Source, string> = {
  facebook: 'Facebook', instagram: 'Instagram', website: 'Website', banner: 'Banner', leaflet: 'Leaflet',
  fbgroups: 'FB groups', phone: 'Phone', walk_in: 'Walk-in', word_of_mouth: 'Word of mouth', other: 'Other',
};
export const LOST_REASONS: Array<[LostReason, string]> = [
  ['has_dentist', 'Already has a dentist'], ['moved_away', 'Moved away'], ['too_far', 'Too far'],
  ['by_mistake', 'Signed up by mistake'], ['doesnt_want_to_wait', "Doesn't want to wait"], ['other', 'Other (note)'],
];
export const LOST_REASONS_OWNER: Array<[LostReason, string]> = [
  ...LOST_REASONS, ['couldnt_reach', "Couldn't reach"], ['duplicate', 'Duplicate'],
];
export const SKIP_REASONS: Array<[SkipReason, string]> = [
  ['not_now', 'Not now'], ['line_busy', 'Line busy'], ['needs_hamza', 'Needs Hamza'],
  ['language_hearing', 'Language or hearing: someone else'], ['other', 'Other'],
];
export const STOP_CHOICES: Array<[StopChannel, string]> = [
  ['all', 'Stop everything'], ['call', 'Only calls'], ['whatsapp', 'Only WhatsApp'], ['email', 'Only email'],
];
export const STOP_HOW: Array<[StopHow, string]> = [
  ['phone', 'Phone'], ['whatsapp', 'WhatsApp'], ['email', 'Email'], ['in_person', 'In person'],
];
export const NEXT_TYPE: Record<NextStepType, string> = {
  ring: 'Ring', callback: 'Call-back', whatsapp: 'WhatsApp', email: 'Email', check_reply: 'Check for a reply', none: 'Nothing set',
};
export const FIXED_TAGS: Array<[string, string]> = [
  ['wrong_number', 'Wrong number'], ['asked_private', 'Asked about private'], ['moved_away', 'Moved away'],
  ['duplicate', 'Duplicate'], ['phone_not_working', 'Phone not working: use email'],
];
export const ADD_SOURCES: Array<[string, string]> = [
  ['phone', 'Phone'], ['walk_in', 'Walk-in'], ['leaflet', 'Leaflet'], ['banner', 'Banner'],
  ['word_of_mouth', 'Word of mouth'], ['facebook', 'Facebook'], ['website', 'Website'],
];
export const LIST_LABELS: Record<string, string> = {
  'ring-today': 'Ring today', 'callbacks-today': 'Call-backs today', 'missing-dob': 'Missing date of birth',
  'address-to-fix': 'Address to fix', 'family-to-get': 'Family names to get', 'anyone-else': 'Anyone else in the family?', 'never-asked-family': 'Never asked about family', 'three-no-answers': '3+ no answers', 'wrong-number': 'Wrong number',
  replies: 'Replies to check', stuck: 'Stuck 3+ days', 'dentally-errors': 'Dentally errors', 'going-in': '✓ Saved',
  'not-reached': 'Not reached (owner decides)', 'cant-reach': "Can't reach", duplicates: 'Possible duplicates',
  'asked-private': 'Asked about private', stopped: 'Stopped', 'not-going-ahead': 'Not going ahead', 'finish-these': 'Finish these', 'on-hold': "On hold – don't call",
};
/** A family member's relationship to the person who signed up (0020), in short words. */
export const REL: Record<string, string> = { partner: 'Partner', child: 'Child', parent: 'Parent', sibling: 'Sibling', other: 'Other' };
export const relWord = (p: { role: string; relationship?: string | null; is_child: boolean }) =>
  (p.role === 'main' ? 'Signed up' : p.relationship ? REL[p.relationship] : p.is_child ? 'Child' : 'Family');
/** What search says when no one matches (the API sends the same, empty_text). */
export const noMatch = (q: string) => `No one matches '${q}'. Try the last 6 digits of their number, or their postcode.`;
/** Lists whose count turns red above 0 (they need action). */
export const ACTION_LISTS = new Set(['finish-these', 'dentally-errors']);
export const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** Plain words for the front desk (owner, Dec 2026: no "AI" or "Claude" shown to receptionists). Server text about the
 *  automatic side ("Claude adds them at its next check", "Sending now (Claude has it)") reads as the clinic doing it. */
const WE: Record<string, string> = { adds: 'add', sends: 'send', has: 'have', handles: 'handle', raises: 'raise', reads: 'read', read: 'read', tries: 'try', checks: 'check', checked: 'checked', is: 'are', was: 'were', emails: 'email', texts: 'text', asked: 'asked', will: 'will', "won't": "won't", "hasn't": "haven't", "isn't": "aren't" };
export function plainWords(s: string): string;
export function plainWords(s: string | null | undefined): string | null | undefined;
export function plainWords(s: string | null | undefined): string | null | undefined {
  if (!s || !/claude|\bAI\b/i.test(s)) return s;
  return s
    .replace(/\bwaits for Claude, who sends it\b/gi, 'waits, then goes')
    .replace(/\s*\b(?:by|from|via|through|for)\s+Claude\b/gi, '')
    .replace(/\bClaude's\b/gi, 'our')
    .replace(/\bClaude\b(\s+)([\w']+)/gi, (_m, sp: string, w: string) => (WE[w.toLowerCase()] ? `we${sp}${WE[w.toLowerCase()]}` : `we${sp}${w}`))
    .replace(/\bClaude\b/gi, 'us')
    .replace(/\bits next check\b/gi, 'the next check')
    .replace(/\bAI\b/g, 'automatic')
    .replace(/(^|[.!?…]\s+|\(|·\s+)we\b/g, (_m, p: string) => `${p}We`);
}
