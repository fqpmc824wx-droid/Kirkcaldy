#!/bin/bash
# Write "What they've told us" cards + history lines into the live CRM.
# usage: crm_log.sh entries.json   where entries = [{"pid":"01M..."|"id":123|"phone":"+447...","ch":"whatsapp|messenger|text|email|call","card":"...","act":"history line or null"}]
# The CRM's own checks run on every card (no NHS wording, health details, other practices). Prints one line per entry.
set -u; R="$(cd "$(dirname "$0")" && pwd)"; W=${WORK:-/tmp/kd-ops}; mkdir -p $W; chmod 700 $W
B64=$(base64 -w0 "$1")
cat > $W/crm_log_job.sh <<EOS
P=/opt/alt/php83/usr/bin/php
umask 077
echo '$B64' | base64 -d > storage/ops/tu.json
cat > storage/ops/tu.php <<'PHPX'
<?php
require __DIR__ . '/../../app/bootstrap.php';
use KD\Core\Db; use KD\Core\Crypto; use KD\Core\Actor; use KD\Domain\Leads; use KD\Domain\ToldUs; use KD\Domain\Activity;
Actor::set(Actor::system());
foreach (json_decode(file_get_contents(__DIR__.'/tu.json'), true) as \$e) {
  \$lead = null;
  if (isset(\$e['id'])) \$lead = Leads::byId((int)\$e['id']);
  elseif (isset(\$e['pid'])) { \$i = Db::val('SELECT id FROM \`lead\` WHERE public_id = :p', ['p'=>\$e['pid']]); \$lead = \$i ? Leads::byId((int)\$i) : null; }
  elseif (isset(\$e['phone'])) { \$i = Db::val('SELECT id FROM \`lead\` WHERE phone_hmac = :h AND erased_at IS NULL ORDER BY id LIMIT 1', ['h'=>Crypto::blindIndex('phone',\$e['phone'])]); \$lead = \$i ? Leads::byId((int)\$i) : null; }
  \$tag = \$e['pid'] ?? \$e['id'] ?? \$e['phone'] ?? '?';
  if (!\$lead) { echo "\$tag: NOT IN CRM\n"; continue; }
  if (!empty(\$e['card'])) {
    [\$changes, \$err] = ToldUs::parse([\$e['ch'] => \$e['card']], \$lead);
    if (\$err) { echo "\$tag: CARD REFUSED ".json_encode(\$err)."\n"; continue; }
    [\$cols, \$old, \$new] = ToldUs::apply(\$lead, \$changes, 'claude');
    if (\$cols) Leads::update(\$lead, \$cols, 'lead_update', ['before'=>['told_us'=>\$old], 'after'=>['told_us'=>\$new], 'reason'=>'Claude (inbox log)', 'op'=>'update', 'bump'=>false]);
  }
  if (!empty(\$e['act'])) Activity::add((int)\$lead['id'], \$e['ch']==='email' ? 'email' : 'note', ['text'=>\$e['act'], 'meta'=>['label'=>'Logged by Claude']]);
  echo "\$tag (#{\$lead['id']}): saved\n";
}
PHPX
\$P storage/ops/tu.php 2>&1 | tail -30; rm -f storage/ops/tu.php storage/ops/tu.json
EOS
bash $R/job.sh $W/crm_log_job.sh 15 2>&1 | grep -vE "^uploaded|^done|^$"
bash $R/job.sh $R/clean_job.sh 15 >/dev/null; rm -f $W/crm_log_job.sh
