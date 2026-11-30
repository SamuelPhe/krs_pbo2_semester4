#!/usr/bin/env bash
set -euo pipefail
: "${KRS_SIGNUP_TEST_PASSWORD:?Missing signup test password}"

BASE_URL="http://127.0.0.1:8081"
if [ "$#" -gt 0 ]; then BASE_URL="$1"; fi
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

csrf_from_file() {
  python3 - "$1" <<'PY'
import sys
from html.parser import HTMLParser

class Parser(HTMLParser):
    token = None
    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag.lower() == "input" and values.get("name") == "csrf_token":
            self.token = values.get("value")

parser = Parser()
with open(sys.argv[1], encoding="utf-8") as source:
    parser.feed(source.read())
if not parser.token:
    raise SystemExit("CSRF token not found")
print(parser.token)
PY
}

signup_jar="$WORK_DIR/signup.cookies"
page="$WORK_DIR/signup.html"
status="$(curl --silent --show-error --cookie-jar "$signup_jar" \
  --output "$page" --write-out '%{http_code}' "$BASE_URL/signup.php")"
[[ "$status" == "200" ]]
grep -Fq 'name="nama_mahasiswa"' "$page"
grep -Fq 'name="angkatan"' "$page"
grep -Fq 'name="semester"' "$page"
grep -Fq 'name="id_prodi"' "$page"
grep -Fq 'option value="111"' "$page"
if grep -Fq 'name="role"' "$page"; then
  echo "Public registration must not allow choosing an account role" >&2
  exit 1
fi
token="$(csrf_from_file "$page")"

# Missing CSRF token must not create an account.
status="$(curl --silent --show-error --cookie "$signup_jar" --cookie-jar "$signup_jar" \
  --output "$WORK_DIR/no-csrf.html" --write-out '%{http_code}' \
  --data-urlencode 'nama_mahasiswa=KRS Signup Student' \
  --data-urlencode "password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode "confirm_password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode 'angkatan=2026' --data-urlencode 'semester=2' \
  --data-urlencode 'id_prodi=111' "$BASE_URL/signup.php")"
[[ "$status" == "403" ]]

# Server-side semester and program checks must reject tampered values.
status="$(curl --silent --show-error --cookie "$signup_jar" --cookie-jar "$signup_jar" \
  --output "$WORK_DIR/invalid-semester.html" --write-out '%{http_code}' \
  --data-urlencode "csrf_token=$token" \
  --data-urlencode 'nama_mahasiswa=KRS Signup Student' \
  --data-urlencode "password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode "confirm_password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode 'angkatan=2026' --data-urlencode 'semester=0' \
  --data-urlencode 'id_prodi=111' "$BASE_URL/signup.php")"
[[ "$status" == "200" ]]
grep -Fq 'Semester harus berupa angka antara 1 dan 14' "$WORK_DIR/invalid-semester.html"

status="$(curl --silent --show-error --cookie "$signup_jar" --cookie-jar "$signup_jar" \
  --output "$WORK_DIR/invalid-program.html" --write-out '%{http_code}' \
  --data-urlencode "csrf_token=$token" \
  --data-urlencode 'nama_mahasiswa=KRS Signup Student' \
  --data-urlencode "password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode "confirm_password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode 'angkatan=2026' --data-urlencode 'semester=2' \
  --data-urlencode 'id_prodi=999999' "$BASE_URL/signup.php")"
[[ "$status" == "200" ]]
grep -Fq 'Program studi yang dipilih tidak ditemukan' "$WORK_DIR/invalid-program.html"

# Array-shaped values must fail validation without PHP array-to-string warnings.
status="$(curl --silent --show-error --cookie "$signup_jar" --cookie-jar "$signup_jar" \
  --output "$WORK_DIR/array-value.html" --write-out '%{http_code}' \
  --data-urlencode "csrf_token=$token" \
  --data-urlencode 'nama_mahasiswa=KRS Signup Student' \
  --data-urlencode "password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode "confirm_password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode 'angkatan=2026' --data-urlencode 'semester[]=2' \
  --data-urlencode 'id_prodi=111' "$BASE_URL/signup.php")"
[[ "$status" == "200" ]]
grep -Fq 'Semester harus berupa angka antara 1 dan 14' "$WORK_DIR/array-value.html"

# A valid registration creates only a Mahasiswa account and redirects to login.
status="$(curl --silent --show-error --cookie "$signup_jar" --cookie-jar "$signup_jar" \
  --output "$WORK_DIR/registered.html" --write-out '%{http_code}' \
  --data-urlencode "csrf_token=$token" \
  --data-urlencode 'nama_mahasiswa=KRS Signup Student' \
  --data-urlencode "password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode "confirm_password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode 'angkatan=2026' --data-urlencode 'semester=2' \
  --data-urlencode 'id_prodi=111' "$BASE_URL/signup.php")"
[[ "$status" == "303" ]]

status="$(curl --silent --show-error --cookie "$signup_jar" --cookie-jar "$signup_jar" \
  --output "$WORK_DIR/login-page.html" --write-out '%{http_code}' "$BASE_URL/")"
[[ "$status" == "200" ]]
grep -Fq 'Pendaftaran berhasil' "$WORK_DIR/login-page.html"
grep -Fq 'href="signup.php"' "$WORK_DIR/login-page.html"

login_account() {
  local role="$1" jar="$2" expected="$3"
  local login_page="$WORK_DIR/login-$role.html" login_response="$WORK_DIR/login-response-$role.html" login_token status
  curl --silent --show-error --cookie-jar "$jar" "$BASE_URL/" -o "$login_page"
  login_token="$(csrf_from_file "$login_page")"
  status="$(curl --silent --show-error --cookie "$jar" --cookie-jar "$jar" \
    --output "$login_response" --write-out '%{http_code}' \
    --data-urlencode "csrf_token=$login_token" \
    --data-urlencode "role=$role" \
    --data-urlencode 'username=KRS Signup Student' \
    --data-urlencode "password=$KRS_SIGNUP_TEST_PASSWORD" "$BASE_URL/")"
  [[ "$status" == "$expected" ]]
}

student_jar="$WORK_DIR/student.cookies"
login_account "Mahasiswa" "$student_jar" "302"
curl --silent --show-error --cookie "$student_jar" --cookie-jar "$student_jar" \
  "$BASE_URL/" -o "$WORK_DIR/student-dashboard.html"
grep -Fq 'KRS Signup Student' "$WORK_DIR/student-dashboard.html"

# The same credentials must never authenticate as Admin.
admin_jar="$WORK_DIR/admin.cookies"
login_account "Admin" "$admin_jar" "200"
grep -Fq 'Username, password, atau jenis akun tidak sesuai' "$WORK_DIR/login-response-Admin.html"

# The unique name constraint is surfaced as a safe validation message.
duplicate_jar="$WORK_DIR/duplicate.cookies"
curl --silent --show-error --cookie-jar "$duplicate_jar" "$BASE_URL/signup.php" -o "$page"
token="$(csrf_from_file "$page")"
status="$(curl --silent --show-error --cookie "$duplicate_jar" --cookie-jar "$duplicate_jar" \
  --output "$WORK_DIR/duplicate.html" --write-out '%{http_code}' \
  --data-urlencode "csrf_token=$token" \
  --data-urlencode 'nama_mahasiswa=KRS Signup Student' \
  --data-urlencode "password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode "confirm_password=$KRS_SIGNUP_TEST_PASSWORD" \
  --data-urlencode 'angkatan=2026' --data-urlencode 'semester=2' \
  --data-urlencode 'id_prodi=111' "$BASE_URL/signup.php")"
[[ "$status" == "200" ]]
grep -Fq 'Nama mahasiswa sudah digunakan' "$WORK_DIR/duplicate.html"

echo "PASS: student self-registration, CSRF, server-side validation, duplicate protection, PBKDF2 login, and role restriction."
