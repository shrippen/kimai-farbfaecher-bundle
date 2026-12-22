#!/usr/bin/env bash
# CI: installs the release zip into an installed Kimai and tests it end to end.
#
#   dev/ci.sh <kimai-dir> <FarbfaecherBundle-x.y.z.zip>
#
#   zip ──► var/plugins/FarbfaecherBundle ──► kimai:reload ──► lint:container / twig / xliff
#       ──► admin + sample data (dev/seed.php) ──► PHPUnit (dev/tests): color math, planning, writing (rolled back)
#       ──► kimai:farbfaecher:analyze (no critical clash left, no duplicate color)
#       ──► php -S: login, overview, plan preview, suggest JSON, apply ──► undo, apply ──► history ──► restore
#       ──► export a color scheme ──► apply ──► import it ──► undo
#
# env: DATABASE_URL, e.g. mysql://kimai:kimai@127.0.0.1:3306/kimai?charset=utf8mb4&serverVersion=10.11.0-MariaDB
set -euo pipefail
trap 'echo "FAIL: unexpected error in line $LINENO" >&2' ERR

KIMAI="$(cd "$1" && pwd)"
ZIP="$(cd "$(dirname "$2")" && pwd)/$(basename "$2")"
HERE="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$KIMAI/var/plugins/FarbfaecherBundle"
PORT="${CI_PORT:-8765}"
BASE="http://127.0.0.1:$PORT"
ADMIN_PASS="ci-admin-pass"
: "${DATABASE_URL:?DATABASE_URL is required}"

# unlimited memory: warming up the Twig cache needs more than the usual 128 MB CLI limit
console() { php -d memory_limit=-1 "$KIMAI/bin/console" --no-interaction "$@"; }
fail() { echo "FAIL: $*" >&2; exit 1; }
step() { echo; echo "── $*"; }

step "Install zip"
rm -rf "$PLUGIN"
mkdir -p "$KIMAI/var/plugins"
php -r '$z = new ZipArchive(); $z->open($argv[1]) === true || exit(1); $z->extractTo($argv[2]) || exit(1);' "$ZIP" "$KIMAI/var/plugins"
test -f "$PLUGIN/FarbfaecherBundle.php" || fail "zip does not contain FarbfaecherBundle/FarbfaecherBundle.php"
test ! -e "$PLUGIN/dev" || fail "dev/ must not be part of the zip"
console kimai:reload
console kimai:plugin | grep -q FarbfaecherBundle || fail "plugin not loaded"

step "Lint"
console lint:container
console lint:twig "$PLUGIN/Resources/views"
console lint:xliff "$PLUGIN/Resources/translations"
test "$(console debug:router | grep -c farbfaecher)" -ge 6 || fail "routes missing"

step "Sample data"
console kimai:user:create admin admin@example.test ROLE_SUPER_ADMIN "$ADMIN_PASS"
php "$HERE/seed.php" | php -r '
    $url = parse_url(getenv("DATABASE_URL"));
    $dsn = sprintf("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4", $url["host"], $url["port"] ?? 3306, ltrim($url["path"], "/"));
    $pdo = new PDO($dsn, urldecode($url["user"]), urldecode($url["pass"] ?? ""), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (array_filter(array_map("trim", explode(";\n", stream_get_contents(STDIN)))) as $sql) { $pdo->exec($sql); }
    echo $pdo->query("SELECT COUNT(*) FROM kimai2_timesheet")->fetchColumn(), " timesheets\n";
'
console cache:pool:clear cache.app

step "Tests"
KIMAI_DIR="$KIMAI" APP_ENV=prod php -d memory_limit=-1 "$KIMAI/vendor/bin/phpunit" -c "$HERE/phpunit.xml"

step "Analysis"
for strategy in hierarchical distinct; do
    out="$(console kimai:farbfaecher:analyze --limit 0 --plan clashes --strategy "$strategy")"
    line="$(grep -E '^Plan' <<< "$out")"
    echo "$strategy: $line"
    after="$(sed -E 's/.*→ ([0-9]+)\/([0-9]+)\/([0-9]+).*/\1/' <<< "$line")"
    test "$after" = "0" || fail "$strategy leaves $after critical clashes"
    dupes="$(grep -E '^  customer ' <<< "$out" | awk '{print $(NF-1)}' | sort | uniq -d | wc -l)"
    test "$dupes" = "0" || fail "$strategy gives $dupes colors to several customers"
done

step "HTTP"
# EGPCS: the built-in server otherwise hides environment variables (DATABASE_URL) from Symfony
# no JIT: with it (setup-php turns it on) PHP 8.3 now and then dies with a segmentation fault here
php -d memory_limit=-1 -d variables_order=EGPCS -d opcache.jit=disable -S "127.0.0.1:$PORT" -t "$KIMAI/public" "$KIMAI/public/index.php" > /tmp/farbfaecher-ci-http.log 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null || true' EXIT
for _ in $(seq 1 30); do curl -sf -o /dev/null "$BASE/en/login" && break; sleep 1; done

JAR="$(mktemp)"
token="$(curl -sf -c "$JAR" -b "$JAR" "$BASE/en/login" | grep -oE 'name="_csrf_token" value="[^"]+"' | sed -E 's/.*value="([^"]+)"/\1/')"
test -n "$token" || fail "no login token"
curl -sf -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "_username=admin" --data-urlencode "_password=$ADMIN_PASS" --data-urlencode "_csrf_token=$token" "$BASE/en/login_check"

check() {
    local url="$1" expect="$2" body code
    body="$(mktemp)"
    code="$(curl -s -o "$body" -w '%{http_code}' -c "$JAR" -b "$JAR" -H 'Accept: text/html,application/json' "$BASE$url")"
    test "$code" = "200" || { tail -20 /tmp/farbfaecher-ci-http.log >&2; fail "$url: HTTP $code"; }
    grep -q "$expect" "$body" || fail "$url: missing \"$expect\""
    echo "ok $url"
}
check "/en/admin/farbfaecher" "farbfaecher_clashes"
# the tiles stress a clash level as the lists do: critical 3, warning 2, info 1
check "/en/admin/farbfaecher" 'data-kpu-tier="2" title="Warning: '
version="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["version"];' "$PLUGIN/composer.json")"
check "/en/admin/farbfaecher" "data-kpu-update=\"kimai-farbfaecher\" data-kpu-version=\"$version\""
check "/en/admin/farbfaecher/plan?scope=clashes&strategy=hierarchical" "farbfaecher-plan"
check "/en/admin/farbfaecher/plan?scope=clashes&strategy=hierarchical" 'data-kpu-tier="2" title="Warning: '
check "/en/admin/farbfaecher/suggest?type=project&id=1&color=%230000ff" '"suggestions"'
check "/en/admin/system-config/edit/farbfaecher" "Palette size"
check "/en/admin/system-config/edit/farbfaecher" "Check for updates"

# switched off: no hint in the page, so no request
php -r '
    $url = parse_url(getenv("DATABASE_URL"));
    $dsn = sprintf("mysql:host=%s;port=%d;dbname=%s", $url["host"], $url["port"] ?? 3306, ltrim($url["path"], "/"));
    (new PDO($dsn, urldecode($url["user"]), urldecode($url["pass"] ?? "")))
        ->exec("INSERT INTO kimai2_configuration (name, value) VALUES (\"farbfaecher.update_check\", \"0\")");
'
console cache:pool:clear cache.app > /dev/null
overview="$(curl -sf -b "$JAR" "$BASE/en/admin/farbfaecher")"
grep -q "data-kpu-update=\"kimai-farbfaecher\"" <<< "$overview" && fail "update hint although switched off"
echo "ok update check off"

step "Write colors"
# every color of the three types, to compare states
colors() { php "$HERE/colors.php"; }
# post <url> <token> [node key…]: prints the JSON answer, fails on an HTTP error
post() {
    local url="$1" token="$2" args=() key
    shift 2
    for key in "$@"; do args+=(--data-urlencode "ids[]=$key"); done
    curl -s --fail-with-body -c "$JAR" -b "$JAR" -H 'Accept: application/json' --data-urlencode "_token=$token" "${args[@]}" "$BASE$url"
}
json() { php -r '$v = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $v = $v[$k] ?? ""; } echo $v;' "$1"; }
page() { curl -sf -c "$JAR" -b "$JAR" "$BASE$1"; }

# apply_page <html>: applies the plan shown on that page as the page does, sets $answer, fails on an HTTP error
apply_page() {
    local html="$1" url token keys
    url="$(grep -oE '/en/admin/farbfaecher/apply/[0-9a-f]{12}' <<< "$html" | head -1)"
    token="$(grep -A1 "$url" <<< "$html" | grep -oE 'name="_token" value="[^"]+"' | head -1 | sed -E 's/.*value="([^"]+)"/\1/')"
    mapfile -t keys < <(grep -oE 'name="ids\[\]" value="[^"]+"' <<< "$html" | sed -E 's/.*value="([^"]+)"/\1/')
    test -n "$url" && test -n "$token" && test "${#keys[@]}" -gt 0 || fail "plan page without form"
    answer="$(post "$url" "$token" "${keys[@]}")"
}
# apply_plan: the same with a fresh plan
apply_plan() { apply_page "$(page "/en/admin/farbfaecher/plan?scope=clashes&strategy=hierarchical")"; }
# upload <file> <token>: prints the page that follows the upload
upload() {
    curl -sfL -c "$JAR" -b "$JAR" -F "scheme_form[file]=@$1" -F "scheme_form[_token]=$2" "$BASE/en/admin/farbfaecher/import"
}

before="$(colors)"
apply_plan || fail "apply: $answer"
test "$(colors)" != "$before" || fail "apply changed nothing"
echo "ok apply: $(json message <<< "$answer")"

post "$(json undo.url <<< "$answer")" "$(json undo.token <<< "$answer")" > /dev/null || fail "undo: request failed"
test "$(colors)" = "$before" || fail "undo does not bring back every color"
echo "ok undo"

apply_plan || fail "apply: $answer"
backup="$(json undo.url <<< "$answer" | grep -oE 'backup-[0-9a-f-]+')"
html="$(page "/en/admin/farbfaecher")"
grep -q "$backup" <<< "$html" || fail "history without $backup"
check "/en/admin/farbfaecher/history/$backup" "Is reset"
check "/en/admin/farbfaecher?page=99" "$backup"
# a full page of newer ones moves the oldest backup to page 2
data="$KIMAI/var/data/farbfaecher"
for i in $(seq 10 29); do cp "$data/$backup.json" "$data/backup-20990101-0000$i-000000.json"; done
grep -q "$backup" <<< "$(page "/en/admin/farbfaecher")" && fail "page 1 is not limited"
check "/en/admin/farbfaecher?page=2" "$backup"
rm "$data"/backup-20990101-*.json
code="$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE/en/admin/farbfaecher/history/backup-20000101-000000-000000")"
test "$code" = "404" || fail "unknown backup: HTTP $code"
echo "ok unknown backup 404"
post "/en/admin/farbfaecher/restore/$backup" "$(json undo.token <<< "$answer")" > /dev/null || fail "restore: request failed"
test "$(colors)" = "$before" || fail "restore does not bring back every color"
echo "ok restore"

# a file in the way of the backup folder: an error message, no color changed
backups="$KIMAI/var/data/farbfaecher"
mv "$backups" "$backups.aside"
touch "$backups"
apply_plan && fail "apply without a backup"
rm "$backups"
mv "$backups.aside" "$backups"
test "$(colors)" = "$before" || fail "colors changed without a backup"
grep -q "backup could not be written" <<< "$answer" || fail "no error without a backup: $answer"
echo "ok no backup, no change"

html="$(page "/en/admin/farbfaecher/plan?scope=clashes&strategy=hierarchical")"
apply_url="$(grep -oE '/en/admin/farbfaecher/apply/[0-9a-f]{12}' <<< "$html" | head -1)"
for url in "$apply_url" "/en/admin/farbfaecher/undo/$backup" "/en/admin/farbfaecher/restore/$backup"; do
    answer="$(post "$url" wrong)" && fail "$url accepts a wrong token"
    grep -q "invalid security token" <<< "$answer" || fail "$url with a wrong token: $answer"
done
echo "ok token check"

step "Color scheme file"
scheme="$(mktemp)"
page "/en/admin/farbfaecher/export" > "$scheme"
grep -q '^format: 1' "$scheme" || fail "export without format"
original="$(colors)"
apply_plan || fail "apply: $answer"
changed="$(colors)"
test "$changed" != "$original" || fail "apply changed nothing"
form_token="$(page "/en/admin/farbfaecher" | grep -oE 'name="scheme_form\[_token\]"[^>]*value="[^"]+"' | sed -E 's/.*value="([^"]+)"/\1/')"
test -n "$form_token" || fail "no upload form"

echo "format: 2" > "$scheme.bad"
# flash messages arrive as a JavaScript string: blanks are written \u0020
html="$(upload "$scheme.bad" "$form_token")"
grep -qF 'Unknown\u0020format' <<< "$html" || fail "no error for a wrong format"
html="$(upload "$scheme" wrong)"
grep -qF 'file\u0020was\u0020not\u0020accepted' <<< "$html" || fail "upload with a wrong token accepted"
echo "ok bad uploads"

apply_page "$(upload "$scheme" "$form_token")" || fail "import: $answer"
# every entry with a color in the file has it again, the others are left alone
lost="$(comm -23 <(grep -v ' -$' <<< "$original" | sort) <(colors | sort))"
test -z "$lost" || fail "import does not bring back: $lost"
echo "ok import: $(json message <<< "$answer")"
post "$(json undo.url <<< "$answer")" "$(json undo.token <<< "$answer")" > /dev/null || fail "undo: request failed"
test "$(colors)" = "$changed" || fail "undo of the import does not bring back every color"
echo "ok undo of the import"

echo
echo "All checks passed."
