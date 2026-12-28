-- /club 「신청서 작성하기」 주소 바꾸기: 2026년 신청서 → 2027년 신청서 (2026-12-28 주인 결정)
-- 신청 버튼(/club, /work/programs/vibecoding-club)은 work_programs.application_url을 읽는다.
-- 시드(RenewalSeed.php)는 slug가 있으면 넣지 않으므로 운영 DB는 이 UPDATE나 관리 화면 수정으로만 바뀐다.
-- 관리자가 이미 다른 주소로 고쳤으면 건드리지 않는다(WHERE application_url 조건).
-- 적용: 운영 DB 백업 뒤 phpMyAdmin에서 실행. 여러 번 실행해도 안전.
-- 되돌리기: 두 주소를 서로 바꿔 실행한다.
UPDATE work_programs SET application_url = 'https://zealot-survey.vercel.app/8x5klrQj6Qw8', revision = revision + 1 WHERE slug = 'vibecoding-club' AND application_url = 'https://zealot-survey.vercel.app/RJXag60aMfMT';
