-- Temporary ROS POS cashier accounts.
-- Login uses username + password. Emails use the reserved, non-deliverable example.test domain.
-- The insert is safe to rerun: existing user details are left unchanged and missing role links are added.
-- Confirm the preflight query returns the cashier role before running the rest.

SELECT id AS cashier_role_id FROM roles WHERE name = 'cashier';
START TRANSACTION;

INSERT IGNORE INTO users (name, username, email, password, is_active, staff_session_version, created_at, updated_at)
VALUES
    ('Marvie', 'cashier_marvie', 'marvie.cashier@example.test', '$2y$12$45hgPNAA4fjHO8f2l1tqKeDiNm97ZmZrN8h8G4WTyv3Ay6IbkthAa', 1, 0, NOW(), NOW()),
    ('Jira', 'cashier_jira', 'jira.cashier@example.test', '$2y$12$4wg.O6W6CZTPG9waGh1THeNr3EWAtyqCLCwGV/vCOgrdDQpnn3HVi', 1, 0, NOW(), NOW()),
    ('Mary Criz', 'cashier_mary_criz', 'mary_criz.cashier@example.test', '$2y$12$g1r/JOplXp/Mql5czcg1cOUlYbB3jnpKAjvzGlPwsjUzL6xCDozMS', 1, 0, NOW(), NOW()),
    ('Jonielyn', 'cashier_jonielyn', 'jonielyn.cashier@example.test', '$2y$12$aZoN8kuZe92oEvRfQEPjfupgf2B5N6kFdT0/JAb2Nmiqcz5O6.O36', 1, 0, NOW(), NOW());

INSERT IGNORE INTO role_user (user_id, role_id)
SELECT u.id, r.id
FROM users u
JOIN (
    SELECT 'cashier_marvie' AS username, 'marvie.cashier@example.test' AS email
    UNION ALL
    SELECT 'cashier_jira' AS username, 'jira.cashier@example.test' AS email
    UNION ALL
    SELECT 'cashier_mary_criz' AS username, 'mary_criz.cashier@example.test' AS email
    UNION ALL
    SELECT 'cashier_jonielyn' AS username, 'jonielyn.cashier@example.test' AS email
) AS staff ON staff.username = u.username AND staff.email = u.email
JOIN roles r ON r.name = 'cashier';

COMMIT;

SELECT u.name, u.username, u.email, r.name AS role, u.is_active
FROM users u
JOIN role_user ru ON ru.user_id = u.id
JOIN roles r ON r.id = ru.role_id
WHERE r.name = 'cashier'
  AND u.username IN ('cashier_marvie', 'cashier_jira', 'cashier_mary_criz', 'cashier_jonielyn')
ORDER BY FIELD(u.username, 'cashier_marvie', 'cashier_jira', 'cashier_mary_criz', 'cashier_jonielyn');
