# usage: job.sh <local job script> [polls]
S="$(cd "$(dirname "$0")" && pwd)"
R=$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')
bash $S/upload.sh "$1" "kdjob-$R.sh" >/dev/null && echo "uploaded kdjob-$R $(date +%T)"
for i in $(seq 1 ${2:-30}); do sleep 20; C=$(curl -s -m 30 -H "Authorization: Bearer proxy-injected" -G "https://developers.hostinger.com/api/hosting/v1/accounts/u780084456/domains/team.kirkcaldydental.co.uk/files/content" --data-urlencode "path=kdt-$R.txt" | python3 -c "import json,sys
try: print(json.load(sys.stdin).get(\"content\",\"\"))
except Exception: pass"); echo "$C" | grep -q "KD-END" && break; done
echo "$C" | head -c 20000; echo; echo "done $(date +%T)"
