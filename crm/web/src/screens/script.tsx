// What to say (DESIGN.md §4.4.1 right pane, §4.4.5 sheet, §12.3–§12.4). The wording comes from the
// server (approved templates, merged for this person); the UI never writes patient-facing lines itself.
import { useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import type { QuestionKey, Script } from '../api/types';
import { Icon, toast } from '../ui/kit';
import { time, day } from '../lib/time';
import { errMsg } from './common';

export const NEVER_SAY = "No opening date or month · No other practice or group · Private only if they ask · Never 'text us' · No prices · Never 'first come, first served', 'limited places', 'taking on / accepting / registering NHS patients' · Never 'NHS patients welcome', 'get you registered', 'find an NHS dentist', 'NHS waiting list'";

export function ScriptPanel({ script, leadId, onAskHamza, onFamily }: {
  script: Script; leadId?: string; onAskHamza?: (prefill: string) => void; onFamily?: () => void;
}) {
  const [shown, setShown] = useState<{ key: QuestionKey; text: string } | null>(null);
  const tap = async (key: QuestionKey, text: string, chip: string) => {
    setShown({ key, text });
    if (!leadId) return;
    try {
      const r = await api.question(leadId, key);
      setShown({ key, text: r.answer || text });
      if (r.tag_added) toast('Tagged: Asked about private');
      if (r.opens === 'ask_hamza' || key === 'Q_OTHER') onAskHamza?.(`They asked: ${chip === 'Something else' ? '' : chip}`);
      if (r.opens === 'family' || key === 'Q_FAMILY') onFamily?.();
    } catch (e) {
      toast(errMsg(e));
      if (key === 'Q_OTHER') onAskHamza?.('They asked: ');
    }
  };
  const sections = script.sections.filter((s) => s.key !== 'S3' || script.show_family);
  return (
    <div class="stack">
      <div>
        <h2 class="eyebrow">What to say</h2>
        {sections.map((s, i) => (
          <div class="script-sec" key={s.key}>
            <div class="t"><span class="tnum">{i + 1}</span>{s.title}</div>
            <p>"{s.text.replace(/\{(dob_words|line1|postcode|last)\}/g, '…')}"</p>
          </div>
        ))}
        {script.voicemail ? (
          <div class="script-sec">
            <div class="t"><Icon name="phone" size={16} />Voicemail (once only)</div>
            {script.voicemail.left_at || !script.voicemail.allowed ? (
              <p><span class="strike">"{script.voicemail.text}"</span><br /><span class="meta">{script.voicemail.struck_text || (script.voicemail.left_at ? `Already left ${day(script.voicemail.left_at)} ${time(script.voicemail.left_at)}. Don't leave another.` : "Don't leave another.")}</span></p>
            ) : <p>"{script.voicemail.text}"</p>}
          </div>
        ) : null}
      </div>
      <div>
        <h2 class="eyebrow">They asked…</h2>
        <div class="chips" role="group" aria-label="They asked">
          {script.answers.map((a) => (
            <button type="button" key={a.key} class="qchip" aria-pressed={shown?.key === a.key} onClick={() => tap(a.key, a.text, a.chip)}>{a.chip}</button>
          ))}
        </div>
        {shown ? (
          <div class="answer-box" aria-live="polite">
            <p class="answer-text">"{shown.text}"</p>
          </div>
        ) : null}
      </div>
      <div class="never-say">
        <h2 class="eyebrow">Never say</h2>
        <p>{script.never_say || NEVER_SAY}</p>
      </div>
    </div>
  );
}
