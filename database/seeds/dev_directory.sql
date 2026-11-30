-- dev_directory.sql — FICTIONAL sample tenants for local development of the provider directory.
-- Never run against staging or production. Usage: mysql -u root atech_aircon_dev < database/seeds/dev_directory.sql
SET time_zone = '+08:00';
INSERT INTO businesses (slug, name, status, subscription_plan, subscription_status, phone, email, barangay, city, province, settings) VALUES
('cool-breeze-marikina', 'Cool Breeze Aircon Services', 'active', 'pro', 'active', '0917 555 0143', 'hello@coolbreeze.test', 'Malanday', 'Marikina', 'Metro Manila', '{"coverage_areas":[{"city":"Marikina","barangays":["Malanday","Concepcion Uno","Parang"]},{"city":"Pasig","barangays":["Rosario","Manggahan"]}]}'),
('frostline-pasig', 'Frostline Cooling', 'active', 'starter', 'active', '0918 555 0287', NULL, 'Kapitolyo', 'Pasig', 'Metro Manila', '{"coverage_areas":[{"city":"Pasig","barangays":["Kapitolyo","Ugong","San Antonio"]},{"city":"Mandaluyong","barangays":["Wack Wack"]}]}'),
('polar-tech-qc', 'Polar Tech Aircon', 'active', 'free', 'trialing', '0927 555 0319', NULL, 'Bagumbayan', 'Quezon City', 'Metro Manila', '{"coverage_areas":[{"city":"Quezon City","barangays":["Bagumbayan","Libis","Teachers Village East"]}]}'),
('arctic-hands-cebu', 'Arctic Hands Refrigeration and Aircon', 'active', 'pro', 'active', '0932 555 0461', 'book@arctichands.test', 'Lahug', 'Cebu City', 'Cebu', '{"coverage_areas":[{"city":"Cebu City","barangays":["Lahug","Apas","Kasambagan"]},{"city":"Mandaue","barangays":["Banilad"]}]}'),
('snowcap-davao', 'Snowcap Aircon Davao', 'active', 'starter', 'active', '0945 555 0532', NULL, 'Buhangin', 'Davao City', 'Davao del Sur', NULL),
('chillpoint-makati', 'ChillPoint Aircon Makati', 'active', 'enterprise', 'active', '0956 555 0678', NULL, 'Poblacion', 'Makati', 'Metro Manila', '{"coverage_areas":[{"city":"Makati","barangays":["Poblacion","Bel Air","San Antonio"]},{"city":"Taguig","barangays":["Fort Bonifacio"]}]}'),
('pending-cool-co', 'Pending Cool Co', 'pending', 'free', 'trialing', NULL, NULL, NULL, 'Quezon City', 'Metro Manila', NULL);
