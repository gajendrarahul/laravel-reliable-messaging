-- Runs once, as root, after lrm_test and the lrm user are created.
CREATE DATABASE IF NOT EXISTS lrm_tenant_a CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE DATABASE IF NOT EXISTS lrm_tenant_b CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON lrm_test.* TO 'lrm'@'%';
GRANT ALL PRIVILEGES ON lrm_tenant_a.* TO 'lrm'@'%';
GRANT ALL PRIVILEGES ON lrm_tenant_b.* TO 'lrm'@'%';
FLUSH PRIVILEGES;
