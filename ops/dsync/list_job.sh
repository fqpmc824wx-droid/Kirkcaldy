P=/opt/alt/php83/usr/bin/php
cat > storage/ops/dl.php <<'PHPX'
<?php
require __DIR__ . '/../../app/bootstrap.php';
use KD\Core\Db; use KD\Core\Crypto; use KD\Domain\Names;
$rows = Db::all("SELECT p.* FROM person p JOIN `lead` l ON l.id = p.lead_id WHERE p.erased_at IS NULL AND l.erased_at IS NULL AND l.merged_into_id IS NULL AND l.is_practice = 0
  AND (p.dentally_status IS NULL OR p.dentally_status <> 'in_dentally' OR p.dob_enc IS NULL OR p.address_line1_enc IS NULL)");
$leads = [];
foreach ($rows as $r) {
  $p = Names::person($r); $lid = (int)$r['lead_id'];
  if (!isset($leads[$lid])) { $l = Db::one('SELECT * FROM `lead` WHERE id = :i', ['i'=>$lid]); $ph = null; try { $ph = $l['phone_enc'] ? Crypto::openRow('lead','phone_enc',$l) : null; } catch (\Throwable $e) {} $leads[$lid] = $ph; }
  echo json_encode(['pid'=>(int)$r['id'],'role'=>$r['role'],'first'=>$p['first_name'],'last'=>$p['last_name'],'phone'=>$leads[$lid],'dpid'=>$r['dentally_patient_id'],'has_dob'=>$r['dob_enc']!==null,'has_a1'=>$r['address_line1_enc']!==null,'has_pc'=>$r['postcode']!==null,'status'=>$r['dentally_status']]), "\n";
}
PHPX
echo "B64:$($P storage/ops/dl.php 2>/dev/null | gzip -c | base64 -w0)"; rm -f storage/ops/dl.php
