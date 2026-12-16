-- Temporary ROS POS waiter accounts.
-- Waiters use the server role in this application. Login uses username + password.
-- example.test is a reserved non-deliverable placeholder email domain.
-- The insert is safe to rerun: it leaves existing user details unchanged and adds any missing role links.
-- Check that the preflight query returns a server role before running the rest.

SELECT id AS server_role_id FROM roles WHERE name = 'server';
START TRANSACTION;

INSERT IGNORE INTO users (name, username, email, password, is_active, staff_session_version, created_at, updated_at)
VALUES
    ('Carl', 'waiter_carl', 'carl.waiter@example.test', '$2y$12$VYS6RzTdCvIMtoi4WcikQe6G5zxTe6MaKOgfEEzdSuTNytRroXWFm', 1, 0, NOW(), NOW()),
    ('Lunesa', 'waiter_lunesa', 'lunesa.waiter@example.test', '$2y$12$H166QZHQGYVhKFOCMJXYae0D6yuk1txza8i.YOk2sB9RGtuGGaC7y', 1, 0, NOW(), NOW()),
    ('Jeorge', 'waiter_jeorge', 'jeorge.waiter@example.test', '$2y$12$jKAEmlN4ZAIBFOr9htQCx.cM6OgjRJXX2ZorwUZIDtGjj98TvqZFe', 1, 0, NOW(), NOW()),
    ('Aaron', 'waiter_aaron', 'aaron.waiter@example.test', '$2y$12$iOaIkHjbswWNc/UpEsMPWON3S7K99dWnbirKNvXrtz728SBWsfC52', 1, 0, NOW(), NOW()),
    ('Jv', 'waiter_jv', 'jv.waiter@example.test', '$2y$12$BTy5oyD0mA3d60ZhtQ.Xg.9iNkhIvNSlcasiRmh9NO0RGeQx4vNRS', 1, 0, NOW(), NOW()),
    ('Mac', 'waiter_mac', 'mac.waiter@example.test', '$2y$12$Vf/goZ4wcIZgc0PxpgWWV.uk/HDpuiwSl3WxTOM.x9r10HSmxxPd.', 1, 0, NOW(), NOW()),
    ('Nelmar', 'waiter_nelmar', 'nelmar.waiter@example.test', '$2y$12$xYqlnaI/xcGTuPyn9xIDMe.VrjT.04Ugh62SUyHW35h9VF.wDODXm', 1, 0, NOW(), NOW()),
    ('Chester', 'waiter_chester', 'chester.waiter@example.test', '$2y$12$0kPawMyfr6FH8h/VXEvjxeHIM4HN0iIX3ZL9q7iGj1sQE7kl5ydMe', 1, 0, NOW(), NOW()),
    ('Christian', 'waiter_christian', 'christian.waiter@example.test', '$2y$12$3Qa8cZiVcUS4xROPMV9DiuoVvQYCPcN5LEalyVDxd4Qgqf0fc7iLe', 1, 0, NOW(), NOW());

INSERT IGNORE INTO role_user (user_id, role_id)
SELECT u.id, r.id
FROM users u
JOIN (
    SELECT 'waiter_carl' AS username, 'carl.waiter@example.test' AS email
    UNION ALL SELECT 'waiter_lunesa', 'lunesa.waiter@example.test'
    UNION ALL SELECT 'waiter_jeorge', 'jeorge.waiter@example.test'
    UNION ALL SELECT 'waiter_aaron', 'aaron.waiter@example.test'
    UNION ALL SELECT 'waiter_jv', 'jv.waiter@example.test'
    UNION ALL SELECT 'waiter_mac', 'mac.waiter@example.test'
    UNION ALL SELECT 'waiter_nelmar', 'nelmar.waiter@example.test'
    UNION ALL SELECT 'waiter_chester', 'chester.waiter@example.test'
    UNION ALL SELECT 'waiter_christian', 'christian.waiter@example.test'
) AS staff ON staff.username = u.username AND staff.email = u.email
JOIN roles r ON r.name = 'server';

COMMIT;

SELECT u.name, u.username, u.email, r.name AS role, u.is_active
FROM users u
JOIN role_user ru ON ru.user_id = u.id
JOIN roles r ON r.id = ru.role_id
WHERE r.name = 'server'
  AND u.username IN ('waiter_carl', 'waiter_lunesa', 'waiter_jeorge', 'waiter_aaron', 'waiter_jv', 'waiter_mac', 'waiter_nelmar', 'waiter_chester', 'waiter_christian')
ORDER BY FIELD(u.username, 'waiter_carl', 'waiter_lunesa', 'waiter_jeorge', 'waiter_aaron', 'waiter_jv', 'waiter_mac', 'waiter_nelmar', 'waiter_chester', 'waiter_christian');

