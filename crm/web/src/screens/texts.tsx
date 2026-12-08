// "Send a text" on the person page (DESIGN.md decision update, 14 Nov; CONTRACT §9.22). Staff queue a text;
// Claude sends it through Dentally at its next check, 08:00–21:00 only. The server re-checks everything.
import { useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { LeadDetailLead, StaffText } from '../api/types';
import { Btn, Glyph, Pick, toast } from '../ui/kit';
import { dayTime } from '../lib/time';
import { plainWords } from '../lib/labels';
import { errMsg, textRule } from './common';

// Accented Latin letters become plain ones, exactly as the server's Texts::normalise does (U+00C0-U+017F
// and Romanian S/T with a comma: NFD without the accents, plus these letters that have no accent to take off).
const LATIN: Record<string, string> = { Æ: 'AE', æ: 'ae', Ð: 'D', ð: 'd', Ø: 'O', ø: 'o', Þ: 'Th', þ: 'th', ß: 'ss', Đ: 'D', đ: 'd', Ħ: 'H', ħ: 'h', ı: 'i', Ĳ: 'IJ', ĳ: 'ij', ĸ: 'k', Ŀ: 'L', ŀ: 'l', Ł: 'L', ł: 'l', Œ: 'OE', œ: 'oe', Ŧ: 'T', ŧ: 't', ſ: 's', Ŋ: 'N', ŋ: 'n', ŉ: "'n" };
/** Curly quotes, dashes, ellipses and accented letters (Łukasz, Zoë) become plain characters (as the server does). */
export const plain = (s: string) => s.replace(/[\u00C0-\u017F\u0218-\u021B]/g, (c) => LATIN[c] ?? c.normalize('NFD').replace(/[\u0300-\u036F]/g, ''))
  .replace(/[‘’‚′]/g, "'").replace(/[“”„″]/g, '"').replace(/[–—−]/g, '-')
  .replace(/…/g, '...').replace(/[   \t]/g, ' ').replace(/\r\n?/g, '\n').trim();
/** GSM-7 length: these extension characters cost two. */
export const smsLen = (s: string) => [...s].reduce((n, c) => n + ('^{}\\[~]|'.includes(c) ? 2 : 1), 0);
// The never-say list for texts (lint: the server's HouseRules::smsProblems is the full check), checked on the
// words flattened like the server does (line breaks and runs of spaces, "first-come").
const NEVER_IN_TEXTS = /taking on|accepting|regist|limited|first come|first served|guarantee|text us|text me|reply to (our|this) text/i;
const flat = (s: string) => s.replace(/\s+/g, ' ').replace(/([A-Za-z])[-.](?=[A-Za-z]{2})/g, '$1 ');

/** The first problem with a text, in plain words, or '' when it can go. */
export function smsProblem(raw: string): string {
  const s = plain(raw);
  if (!s) return 'Write the message first.';
  const bad = [...new Set(s.match(/[^\x20-\x5F\x61-\x7E\n£]/gu) || [])].slice(0, 5).join(' ');
  if (bad) return `Plain letters only: take out ${bad} (special characters double the cost).`;
  const n = smsLen(s);
  if (n > 160) return `Too long: ${n} of 160 characters (it would cost two texts).`;
  const f = flat(s);
  if (NEVER_IN_TEXTS.test(f)) return 'We never say this (house rules).';
  if (/\bprivate/i.test(f)) return 'Private only if they ask, and never in a text: say it on a call or WhatsApp.';
  return '';
}

const TONE = { sent: ['in', 'ok'], waiting: ['going', 'info'], sending: ['going', 'info'], not_sent: ['error', 'bad'] } as const;

export function TextPanel({ lead, onChange }: { lead: LeadDetailLead; onChange: () => void }) {
  const t = lead.texts;
  const first = t.templates[0];
  // Until someone picks a template or types, the composer shows the first template. So when the templates
  // arrive later (the page opened with a text waiting, then it was cancelled, sent or failed), the box is
  // filled at once, and words already chosen are never overwritten.
  const [picked, setPicked] = useState<{ tpl: string; body: string } | null>(null);
  const tpl = picked ? picked.tpl : first?.key || '';
  const body = picked ? picked.body : first ? plain(first.body) : '';
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const x6 = t.templates.find((x) => x.key === 'X6');
  const problem = x6 && plain(body) === plain(x6.body) ? 'Write your message after the greeting.' : smsProblem(body);
  const override = t.can_override;
  // The same rule as the Calls card (V1.2 B4): no Send until the details are in Dentally and it is texting hours.
  const rule = textRule(lead);
  const earlier = t.earlier || 0;
  const send = async () => {
    if (problem || !rule.ok) return;
    setBusy(true); setErr('');
    try {
      const r = await api.sendText(lead.id, { template_key: tpl || undefined, body: plain(body), override: override || undefined });
      toast(plainWords(r.practice_text) || 'Text queued. It goes out through Dentally at the next check.');
      onChange();
    } catch (e) {
      if (e instanceof ApiError && e.status !== 403) setErr(e.detail);
      else toast(errMsg(e));
    } finally { setBusy(false); }
  };
  const cancel = async (x: StaffText) => {
    try { await api.cancelText(x.id); toast('Text cancelled. Nothing was sent.'); onChange(); } catch (e) { toast(errMsg(e)); }
  };
  return (
    <section class="card pad stack-sm texts" aria-labelledby="tx-h">
      <h2 id="tx-h" class="eyebrow">Send a text</h2>
      <p class="meta">Goes through Dentally at the next check (about every 15 minutes), {t.window.start}–{t.window.end} only.{t.paused ? ' Automatic messages are paused: it waits until they are back on.' : ''}</p>
      {t.blocked && rule.ok ? <p class="status st-plain st-info"><Glyph name="missing" tone="info" />{plainWords(t.blocked.text)}</p> : null}
      {rule.why ? <p class="status st-plain st-info"><Glyph name="missing" tone="info" />{rule.why}</p> : null}
      {rule.ok ? (
        <div class="stack-sm">
          <label class="vh" for={`tx-t-${lead.id}`}>Message</label>
          <Pick id={`tx-t-${lead.id}`} value={tpl} options={t.templates.map((x) => [x.key, x.name] as const)} onChange={(k) => {
            setPicked({ tpl: k, body: plain(t.templates.find((x) => x.key === k)?.body || '') }); setErr('');
          }} />
          <label class="vh" for={`tx-b-${lead.id}`}>Text message</label>
          <textarea id={`tx-b-${lead.id}`} class="textarea" maxLength={480} value={body} onInput={(e) => { setPicked({ tpl, body: (e.target as HTMLTextAreaElement).value }); setErr(''); }} />
          <div class="between">
            <span class={`small tnum ${problem || err ? 'st-bad' : 'meta'}`} aria-live="polite">{err || problem || `${smsLen(plain(body))}/160 characters · 1 text`}</span>
            <Btn kind="secondary" size="sm" icon="message-square-text" busy={busy} disabled={!!problem} onClick={send}>{override ? 'Send anyway (owner)' : 'Send text'}</Btn>
          </div>
        </div>
      ) : null}
      {t.items.length ? (
        <ol class="timeline">
          {t.items.map((x) => (
            <li key={x.id}>
              <time class="when" dateTime={x.at}>{dayTime(x.at)}</time>
              <div>
                <div class="who"><Glyph name={TONE[x.status][0]} tone={TONE[x.status][1]} />{plainWords(x.label)}<span class="meta"> · {x.by.name}{x.override ? ' · over the limit' : ''}</span></div>
                {x.reason ? <p class="small st-bad">{x.reason}</p> : null}
                {x.body ? <p class="small tpl-body">{x.body}</p> : null}
                {x.can_cancel ? <Btn kind="quiet" size="sm" onClick={() => cancel(x)}>Cancel it</Btn> : null}
              </div>
            </li>
          ))}
        </ol>
      ) : null}
      <p class="meta">Texts cost money. Most people only need one. Texts sent so far: {t.sent + earlier}{earlier ? ` (${earlier} before the Lead Desk)` : ''}. From here: {t.sent} of {t.cap}.</p>
    </section>
  );
}
