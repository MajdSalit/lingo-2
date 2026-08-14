#!/usr/bin/env bash
# Hits all 21 Student endpoints and prints the HTTP status of each.
# Usage: TOKEN=<sanctum token> COURSE_ID=1 TEACHER_ID=1 QUESTION_ID=1 bash student-api-smoke.sh
set -u

BASE="${BASE:-http://localhost/api/v1}"
COURSE_ID="${COURSE_ID:-1}"
TEACHER_ID="${TEACHER_ID:-1}"
QUESTION_ID="${QUESTION_ID:-1}"
AUTH="Authorization: Bearer ${TOKEN}"
JSON="Content-Type: application/json"
ACCEPT="Accept: application/json"

hit () { # hit <METHOD> <PATH> [BODY]
  local method="$1" path="$2" body="${3:-}"
  local code
  if [ -n "$body" ]; then
    code=$(curl -s -o /dev/null -w '%{http_code}' -X "$method" "$BASE$path" \
      -H "$AUTH" -H "$JSON" -H "$ACCEPT" -d "$body")
  else
    code=$(curl -s -o /dev/null -w '%{http_code}' -X "$method" "$BASE$path" \
      -H "$AUTH" -H "$ACCEPT")
  fi
  printf '%-6s %-44s %s\n' "$method" "$path" "$code"
}

hit GET  "/courses"
hit GET  "/faculty"
hit GET  "/languages"
hit GET  "/working-hours"
hit GET  "/courses/my-courses"
hit GET  "/my-course-details?course_id=${COURSE_ID}"
hit GET  "/courses-completed"
hit POST "/book-appointment" "{\"course_id\":${COURSE_ID}}"
hit POST "/renew-course?course_id=${COURSE_ID}"
hit GET  "/exams/questions?course_id=${COURSE_ID}"
hit POST "/exams/submit" "{\"exam_id\":${COURSE_ID},\"answers\":[{\"question_id\":${QUESTION_ID},\"selected_option\":\"B\"}],\"time_taken_seconds\":1200}"
hit POST "/international-exam-request" "{\"course_id\":${COURSE_ID}}"
hit GET  "/booked-sessions"
hit GET  "/session-instructors?course_id=${COURSE_ID}"
hit GET  "/instructor-schedule?instructor_id=${TEACHER_ID}"
hit POST "/book-session" "{\"course_id\":${COURSE_ID},\"instructor_id\":${TEACHER_ID},\"date\":\"$(date -d '+3 days' +%F)\",\"time\":\"10:00\",\"session_type\":\"virtual\"}"
hit GET  "/profile"
hit POST "/update-profile" "{\"first_name\":\"Omar\",\"last_name\":\"Alhadi\",\"phone_number\":\"+963933123456\"}"
hit GET  "/tools"
hit GET  "/notifications"
hit POST "/fcm-token" "{\"fcm_token\":\"smoke-test-token\"}"
