# usage: upload.sh <localfile> <remote name in public_html>
H='Authorization: Bearer proxy-injected'
R=$(curl -s -m 30 -X POST -H "$H" -H 'Content-Type: application/json' -d '{"username":"u780084456","domain":"team.kirkcaldydental.co.uk"}' https://developers.hostinger.com/api/hosting/v1/files/upload-urls)
URL=$(echo "$R"|python3 -c 'import json,sys;print(json.load(sys.stdin)["url"])'); AK=$(echo "$R"|python3 -c 'import json,sys;print(json.load(sys.stdin)["auth_key"])'); RK=$(echo "$R"|python3 -c 'import json,sys;print(json.load(sys.stdin)["rest_auth_key"])')
SIZE=$(stat -c%s "$1")
curl -s -o /dev/null -w "create %{http_code}\n" -X POST "$URL/$2?override=true" -H "X-Auth: $AK" -H "X-Auth-Rest: $RK" -H "Tus-Resumable: 1.0.0" -H "Upload-Length: $SIZE" -H "Upload-Offset: 0"
curl -s -D - -o /dev/null -m 600 -X PATCH "$URL/$2?override=true" -H "X-Auth: $AK" -H "X-Auth-Rest: $RK" -H "Tus-Resumable: 1.0.0" -H "Content-Type: application/offset+octet-stream" -H "Upload-Offset: 0" --data-binary "@$1" | grep -iE "^HTTP|upload-offset"
echo "size $SIZE"
