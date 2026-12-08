#!/bin/bash
# Every-15-min Dentally -> CRM check. Reads Dentally (Kirkcaldy only), fills only BLANK DOB/first line/postcode in the CRM,
# marks people in_dentally. Never overwrites, never deletes. Prints only counts.
set -u
R="$(cd "$(dirname "$0")/.." && pwd)"; W=${WORK:-/tmp/kd-dsync}; mkdir -p $W; chmod 700 $W
bash $R/job_full.sh $R/dsync/list_job.sh 15 > $W/list.out 2>&1
grep -o 'B64:[A-Za-z0-9+/=]*' $W/list.out | head -1 | cut -c5- | base64 -d | gunzip > $W/list.jsonl; echo "CRM people to check: $(wc -l < $W/list.jsonl)"
python3 -I $R/dsync/match.py $W/list.jsonl > $W/upd.json || exit 1
N=$(python3 -c "import json;print(len(json.load(open('$W/upd.json'))))"); echo "updates found: $N"
B64=$(base64 -w0 $W/upd.json)
cat > $W/apply_job.sh <<EOS
P=/opt/alt/php83/usr/bin/php
echo '$B64' | base64 -d > storage/ops/du.json
cat > storage/ops/da.php <<'PHPX'
<?php
require __DIR__ . '/../../app/bootstrap.php';
use KD\Core\Db; use KD\Core\Crypto; use KD\Core\Clock; use KD\Core\Audit; use KD\Core\Actor; use KD\Core\Ulid; use KD\Domain\Text;
Actor::set(Actor::system());
\$ups = json_decode(file_get_contents(__DIR__.'/du.json'), true) ?: []; \$n=0; \$f=0;
foreach (\$ups as \$u) {
  \$p = Db::one('SELECT * FROM person WHERE id = :i AND erased_at IS NULL', ['i'=>(int)\$u['pid']]); if (!\$p) continue;
  \$set = ['dentally_status'=>'in_dentally','dentally_patient_id'=>\$u['dpid'],'dentally_synced_at'=>Clock::db(),'version'=>(int)\$p['version']+1,'updated_at'=>Clock::db(),'updated_by'=>'claude'];
  \$filled = [];
  if (!empty(\$u['dob']) && \$p['dob_enc'] === null) { \$set['dob_enc']=Crypto::field(\$u['dob']); \$set['dob_hmac']=Crypto::blindIndex('dob',\$u['dob']); \$set['birth_year']=(int)substr(\$u['dob'],0,4); \$filled[]='dob'; }
  if (!empty(\$u['a1']) && \$p['address_line1_enc'] === null) { \$set['address_line1_enc']=Crypto::field(\$u['a1']); \$filled[]='address_line1'; }
  if (!empty(\$u['pc']) && \$p['postcode'] === null) { \$pc=Text::postcode(\$u['pc']); if (\$pc) { \$set['postcode']=\$pc; \$set['postcode_key']=Text::postcodeKey(\$pc); \$filled[]='postcode'; } }
  Db::update('person', \$set, 'id = :id', ['id'=>(int)\$p['id']]);
  Db::exec('UPDATE \`lead\` SET version = version + 1, updated_at = :t, updated_by = \'claude\' WHERE id = :id', ['t'=>Clock::db(),'id'=>(int)\$p['lead_id']]);
  Audit::record('dentally_status','person',(string)\$p['public_id'],['dentally_status'=>\$p['dentally_status']],['dentally_status'=>'in_dentally','dentally_patient_id'=>\$u['dpid'],'filled_from_dentally'=>implode(',',\$filled)],['lead_id'=>(int)\$p['lead_id'],'person_id'=>(int)\$p['id']]);
  \$n++; if (\$filled) \$f++;
}
Db::insert('claude_run', ['public_id'=>Ulid::new(),'started_at'=>Clock::db(),'finished_at'=>Clock::db(),'next_expected_at'=>Clock::db(Clock::now()->modify('+20 minutes')),'counts_json'=>json_encode(['dentally_checked'=>count(\$ups),'marked_in_dentally'=>\$n,'details_filled'=>\$f]),'status'=>'ok']);
echo "marked in Dentally: \$n, details filled: \$f\n";
PHPX
\$P storage/ops/da.php 2>&1 | tail -5; rm -f storage/ops/da.php storage/ops/du.json
EOS
bash $R/job.sh $W/apply_job.sh 15 2>&1 | grep -vE "^uploaded|^done|^$"
bash $R/job.sh $R/clean_job.sh 15 >/dev/null
rm -f $W/list.out $W/list.jsonl $W/upd.json $W/apply_job.sh
