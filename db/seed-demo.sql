-- Do not run on a database that has real data.
-- Demo users, teams, and team members for a newly created empty installation.
-- Demo logins (change these before real deployment):
-- admin@hopeline.local / Admin@123
-- manager@hopeline.local / Manager@123
-- user@hopeline.local and user2@hopeline.local / Responder@123
-- Change any demo account passwords (such as Admin@123) that remain in real data.

INSERT INTO users (name, email, password, role, contact_no, is_verified) VALUES
('LDRRMO Admin',   'admin@hopeline.local',   '$2y$10$I/0Db0zNmO3TfLi7JZarsuD6ryXAdv01.h2c37xUhUC47bYZWgPKe', 'admin',   NULL, 1),
('Command Center', 'manager@hopeline.local', '$2y$10$80oPTDxXp7F10NvA9pkHJOE/NxWsu0ICcBJSkHBhdt8UlqHBM7hs6', 'manager', NULL, 1),
('Responder One',  'user@hopeline.local',    '$2y$10$uca3eTKxVlrRFn92ghyXmuktNMZE0qqfhs8mqEKRFM704CM2XoyM2', 'user',    NULL, 1),
('Responder Two',  'user2@hopeline.local',   '$2y$10$uca3eTKxVlrRFn92ghyXmuktNMZE0qqfhs8mqEKRFM704CM2XoyM2', 'user',    NULL, 1);

INSERT INTO teams (name, description, leader_id) VALUES
('Team 1', 'Primary response crew',   (SELECT id FROM users WHERE email = 'user@hopeline.local')),
('Team 2', 'Secondary response crew', (SELECT id FROM users WHERE email = 'user2@hopeline.local'));

UPDATE users SET team_id = (SELECT id FROM teams WHERE name = 'Team 1') WHERE email = 'user@hopeline.local';
UPDATE users SET team_id = (SELECT id FROM teams WHERE name = 'Team 2') WHERE email = 'user2@hopeline.local';

INSERT INTO team_members (team_id, name) VALUES
((SELECT id FROM teams WHERE name = 'Team 1'), 'Clyde'),
((SELECT id FROM teams WHERE name = 'Team 1'), 'Jamir'),
((SELECT id FROM teams WHERE name = 'Team 2'), 'Juan Dela Cruz'),
((SELECT id FROM teams WHERE name = 'Team 2'), 'Maria Santos');
