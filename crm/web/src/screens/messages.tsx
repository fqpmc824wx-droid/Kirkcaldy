// Messages (DESIGN.md §4.10): Replies to check (Claude raises them; only the first card is gold),
// Templates (approved, read-only until the week-2 editor), What to say (the full script).
// WhatsApps to confirm and Bounced emails are week 1.
import { api } from '../api/endpoints';
import { Empty, LoadError } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { href } from '../lib/router';
import { FlagList } from './common';
import { ScriptPanel, NEVER_SAY } from './script';
import type { QuestionKey, Script, Template } from '../api/types';

const TABS: Array<[string, string]> = [['replies', 'Replies to check'], ['confirm', 'WhatsApps to confirm'], ['bounced', 'Bounced emails'], ['templates', 'Templates'], ['script', 'What to say']];

export function Messages({ tab }: { tab: string }) {
  return (
    <div class="stack">
      <h1 class="page-title">{tab === 'script' ? 'What to say' : 'Messages'}</h1>
      <nav class="tabs" aria-label="Messages">
        {TABS.map(([k, l]) => <a key={k} href={href(`/messages/${k}`)} aria-current={tab === k ? 'page' : undefined}>{l}</a>)}
      </nav>
      {tab === 'replies' ? <Replies /> : tab === 'templates' ? <Templates /> : tab === 'script' ? <WhatToSay /> : (
        <Empty title="Coming later this week" text={tab === 'confirm' ? 'WhatsApps opened here that never got a "Sent?" answer will wait here. Until then, answer "Sent?" when it asks.' : 'Emails that bounce (reported by Claude) will show here. The person page already shows a bounced email.'} />
      )}
    </div>
  );
}
function Replies() {
  const poll = usePoll(() => api.flags({ kind: 'reply_to_check' }), [], 30000);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <p class="meta">Loading…</p>;
  if (!poll.data.flags.length) return <Empty title="No replies to check" text="Claude handles complete details and STOP replies by itself. Anything that needs a person lands here." />;
  return <FlagList flags={poll.data.flags} gold onChanged={poll.reload} />;
}
function Templates() {
  const poll = usePoll(() => api.templates(), [], 0);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <p class="meta">Loading…</p>;
  const groups: Array<[string, string]> = [['whatsapp', 'WhatsApp'], ['email', 'Email']];
  return (
    <div class="stack-lg wrap-narrow">
      <p class="meta">Approved wording only, checked against the house rules. Hamza edits these from week 2.</p>
      {groups.map(([ch, label]) => (
        <section key={ch} class="stack">
          <h2 class="eyebrow">{label}</h2>
          {poll.data!.templates.filter((t) => t.channel === ch && ['W1', 'W2', 'W3', 'W3B', 'W4', 'W5', 'W6', 'E1', 'E2', 'E3'].includes(t.key)).map((t) => (
            <article class="card pad stack-sm" key={t.key}>
              <div class="between"><h3 class="row-name">{t.name}</h3><span class="status st-ok-soft">approved</span></div>
              {t.subject ? <p class="small"><strong>{t.subject}</strong></p> : null}
              <p class="tpl-body">{t.body}</p>
            </article>
          ))}
        </section>
      ))}
    </div>
  );
}
/** The full script, unmerged ({first}, {me} stay as written), built from the approved templates:
 * GET /api/script needs a lead_id, and this tab is about nobody in particular. */
const ORDER = ['Q_NHS', 'Q_PRIVATE', 'Q_OPEN', 'Q_WHERE', 'Q_REGISTER', 'Q_FAMILY', 'Q_LEAVE', 'Q_NUMBER', 'Q_OTHER']; // §12.4
export function scriptFromTemplates(t: Template[]): Script {
  const by = (ch: string) => t.filter((x) => x.channel === ch).sort((a, b) => a.key.localeCompare(b.key));
  const vm = t.find((x) => x.key === 'V1');
  return {
    sections: by('script').map((x) => ({ key: x.key, title: x.name, text: x.body })),
    show_family: true,
    voicemail: { key: 'V1', text: vm?.body || '', allowed: true, left_at: null },
    answers: by('answer').sort((a, b) => ORDER.indexOf(a.key) - ORDER.indexOf(b.key)).map((x) => ({ key: x.key as QuestionKey, chip: x.name, text: x.body })),
    never_say: NEVER_SAY,
  };
}
function WhatToSay() {
  const poll = usePoll(() => api.templates(), [], 0);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <p class="meta">Loading…</p>;
  const script = scriptFromTemplates(poll.data.templates);
  return (
    <div class="wrap-narrow card pad stack">
      <p class="meta">On a call, the names are filled in for you. Here they show as {'{first}'} and {'{me}'}.</p>
      <ScriptPanel script={script} />
    </div>
  );
}
