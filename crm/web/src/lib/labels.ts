// UI labels for the contract enums (CONTRACT.md §5.1). Labels come from here, never from enum values.
import type { Band, LostReason, NextStepType, SkipReason, Source, Stage, StopChannel, StopHow } from '../api/types';

export const STAGE: Record<Stage, string> = {
  new: 'New', awaiting: 'Waiting for reply', tocall: 'To call', callback: 'Call back',
  complete: 'On the list', booked: 'Booked in', lost: 'Not going ahead',
};
export const STAGE_HINT: Record<Stage, string> = {
  new: 'signed up, nobody yet', awaiting: 'Claude asked for details', tocall: 'no reply, give a ring',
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
  'address-to-fix': 'Address to fix', 'family-to-get': 'Family names to get', 'three-no-answers': '3+ no answers', 'wrong-number': 'Wrong number',
  replies: 'Replies to check', stuck: 'Stuck 3+ days', 'dentally-errors': 'Dentally errors', 'going-in': 'Going into Dentally',
  'not-reached': 'Not reached (owner decides)', 'cant-reach': "Can't reach", duplicates: 'Possible duplicates',
  'asked-private': 'Asked about private', stopped: 'Stopped', 'not-going-ahead': 'Not going ahead', 'finish-these': 'Finish these',
};
/** What search says when no one matches (the API sends the same, empty_text). */
export const noMatch = (q: string) => `No one matches '${q}'. Try the last 6 digits of their number, or their postcode.`;
/** Lists whose count turns red above 0 (they need action). */
export const ACTION_LISTS = new Set(['finish-these', 'dentally-errors']);
export const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
