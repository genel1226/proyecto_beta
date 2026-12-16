-- =====================================================================
--  Convivencia de proyecto_beta con la base cmms_test
--  Generado: 2026-12-08 (a partir de la estructura actual de proyecto_beta_v5.1)
--  Actualizado: 2026-12-14 (implementación en licencias y licencia_pagos)
--
--  Crea en cmms_test:
--    · 3 columnas nuevas en users (doble factor de Fortify)
--    · 10 tablas: 4 del módulo de licencias + 6 de soporte de Laravel
--    · 2 vistas del módulo de licencias
--    · (opcional) la tabla beta_migrations con las 20 migraciones de beta
--
--  ¿La base YA tenía la convivencia (script del 2026-12-08)? No ejecutes
--  todo: usa solo la sección 8 (actualización incremental).
--
--  Criterios:
--    · Collation utf8mb4_0900_ai_ci (la de cmms_test), no la unicode_ci de beta.
--    · Llaves int unsigned, igual que users.id, empresas.id y plans.id.
--    · sessions.user_id pasa de bigint a int unsigned (igual que users.id).
--    · No modifica ni borra datos existentes del CMMS.
--
--  IMPORTANTE: las sentencias DDL (CREATE/ALTER) hacen COMMIT implícito en
--  MySQL, así que este script NO se puede deshacer con ROLLBACK. Al final hay
--  una sección comentada para revertirlo a mano si hiciera falta.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 0) Verificación previa: todo debe devolver 0
-- ---------------------------------------------------------------------
SELECT COUNT(*) AS tablas_que_ya_existen
FROM information_schema.tables
WHERE
    table_schema = 'cmms_test'
    AND table_name IN (
        'tipos_usuario',
        'licencias',
        'licencia_detalle_usuarios',
        'licencia_pagos',
        'passkeys',
        'sessions',
        'cache',
        'cache_locks',
        'job_batches',
        'password_reset_tokens',
        'beta_migrations',
        'vw_licencias_dashboard',
        'vw_licencia_detalle_costos'
    );

SELECT
    COUNT(*) AS columnas_two_factor_que_ya_existen
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND table_name = 'users'
    AND column_name LIKE 'two\_factor\_%';

-- ---------------------------------------------------------------------
-- 1) users: columnas de doble factor (Fortify). Nullables: no afectan al CMMS.
-- ---------------------------------------------------------------------
ALTER TABLE cmms_test.users
ADD COLUMN `two_factor_secret` TEXT NULL AFTER `password`,
ADD COLUMN `two_factor_recovery_codes` TEXT NULL AFTER `two_factor_secret`,
ADD COLUMN `two_factor_confirmed_at` TIMESTAMP NULL DEFAULT NULL AFTER `two_factor_recovery_codes`;

-- ---------------------------------------------------------------------
-- 2) Módulo de licencias
-- ---------------------------------------------------------------------
CREATE TABLE cmms_test.tipos_usuario (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `codigo` VARCHAR(10) NOT NULL COMMENT 'GT-1, GT-2, GT-3',
    `nombre` VARCHAR(60) NOT NULL COMMENT 'Ej: Administrador, Jefe Tecnico, Auxiliar',
    `precio_unitario` DECIMAL(10, 2) NOT NULL COMMENT 'Precio de referencia por usuario de este tipo',
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `tipos_usuario_codigo_unique` (`codigo`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.licencias (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `empresa_id` INT UNSIGNED NOT NULL COMMENT 'Cliente que adquirio la licencia (FK a empresas)',
    `plan_id` INT UNSIGNED NOT NULL COMMENT 'FK a plans (Lite/Connect/Ultra/Insight)',
    `reemplaza_a_licencia_id` INT UNSIGNED DEFAULT NULL,
    `codigo_licencia` VARCHAR(40) DEFAULT NULL,
    `fecha_inicio` DATE NOT NULL,
    `fecha_vencimiento` DATE NOT NULL,
    `periodicidad` CHAR(1) NOT NULL DEFAULT 'M' COMMENT 'M=Mensual, A=Anual, P=Personalizada',
    `monto` DECIMAL(12, 2) NOT NULL COMMENT 'Monto por periodo: plan.monto + suma(licencia_detalle_usuarios) + implementacion (si no es unica) - descuento',
    `descuento` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00 COMMENT 'Costo de implementación en USD (0 = sin implementación)',
    `implementacion_unica` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = se cobra solo en el primer pago; 0 = se cobra en cada pago (incluida en monto)',
    `moneda` VARCHAR(5) NOT NULL DEFAULT 'USD',
    `estado` CHAR(1) NOT NULL DEFAULT 'V' COMMENT 'V=Vigente, X=Por vencer, N=Vencida, P=En proceso, C=Cancelada',
    `vendedor_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users, quien registro la venta',
    `observaciones` MEDIUMTEXT,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `licencias_empresa_id_index` (`empresa_id`),
    KEY `licencias_plan_id_index` (`plan_id`),
    KEY `licencias_estado_index` (`estado`),
    KEY `licencias_fecha_vencimiento_index` (`fecha_vencimiento`),
    KEY `licencias_reemplaza_a_foreign` (`reemplaza_a_licencia_id`),
    KEY `licencias_vendedor_foreing` (`vendedor_id`),
    CONSTRAINT `licencias_empresa_id_foreign` FOREIGN KEY (`empresa_id`) REFERENCES cmms_test.empresas (`id`),
    CONSTRAINT `licencias_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES cmms_test.plans (`id`),
    CONSTRAINT `licencias_reemplaza_a_foreign` FOREIGN KEY (`reemplaza_a_licencia_id`) REFERENCES cmms_test.licencias (`id`),
    CONSTRAINT `licencias_vendedor_foreing` FOREIGN KEY (`vendedor_id`) REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.licencia_detalle_usuarios (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `licencia_id` INT UNSIGNED NOT NULL,
    `tipo_usuario_id` INT UNSIGNED NOT NULL,
    `cantidad` INT NOT NULL DEFAULT 0,
    `precio_unitario_aplicado` DECIMAL(10, 2) NOT NULL COMMENT 'Copia de tipos_usuario.precio_unitario al momento de la venta',
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `licencia_detalle_unico` (
        `licencia_id`,
        `tipo_usuario_id`
    ),
    KEY `licencia_detalle_usuarios_tipo_usuario_id_foreign` (`tipo_usuario_id`),
    CONSTRAINT `licencia_detalle_usuarios_licencia_id_foreign` FOREIGN KEY (`licencia_id`) REFERENCES cmms_test.licencias (`id`),
    CONSTRAINT `licencia_detalle_usuarios_tipo_usuario_id_foreign` FOREIGN KEY (`tipo_usuario_id`) REFERENCES cmms_test.tipos_usuario (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.licencia_pagos (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `licencia_id` INT UNSIGNED NOT NULL,
    `fecha_pago` DATETIME NOT NULL,
    `monto` DECIMAL(12, 2) NOT NULL COMMENT 'Total cobrado: periodo + implementacion',
    `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00 COMMENT 'Parte del monto que es implementación en USD (0 = no incluye)',
    `fecha_vencimiento_anterior` DATE DEFAULT NULL COMMENT 'NULL = pago de venta / activación; con fecha = renovación',
    `fecha_vencimiento_nueva` DATE NOT NULL,
    `registrado_por` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users',
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `licencia_pagos_licencia_id_index` (`licencia_id`),
    KEY `licencia_pagos_realizado_foreing` (`registrado_por`),
    CONSTRAINT `licencia_pagos_licencia_id_foreign` FOREIGN KEY (`licencia_id`) REFERENCES cmms_test.licencias (`id`),
    CONSTRAINT `licencia_pagos_realizado_foreing` FOREIGN KEY (`registrado_por`) REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

-- ---------------------------------------------------------------------
-- 3) Soporte de Laravel / Fortify
--    (.env de beta: SESSION_DRIVER, CACHE_STORE y QUEUE_CONNECTION = database)
-- ---------------------------------------------------------------------
CREATE TABLE cmms_test.passkeys (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `credential_id` VARCHAR(255) NOT NULL,
    `credential` JSON NOT NULL,
    `last_used_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `passkeys_credential_id_unique` (`credential_id`),
    KEY `passkeys_user_id_index` (`user_id`),
    CONSTRAINT `passkeys_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES cmms_test.users (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.sessions (
    `id` VARCHAR(255) NOT NULL,
    `user_id` INT UNSIGNED DEFAULT NULL,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `user_agent` TEXT,
    `payload` LONGTEXT NOT NULL,
    `last_activity` INT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `sessions_user_id_index` (`user_id`),
    KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.cache (
    `key` VARCHAR(255) NOT NULL,
    `value` MEDIUMTEXT NOT NULL,
    `expiration` BIGINT NOT NULL,
    PRIMARY KEY (`key`),
    KEY `cache_expiration_index` (`expiration`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.cache_locks (
    `key` VARCHAR(255) NOT NULL,
    `owner` VARCHAR(255) NOT NULL,
    `expiration` BIGINT NOT NULL,
    PRIMARY KEY (`key`),
    KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.job_batches (
    `id` VARCHAR(255) NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `total_jobs` INT NOT NULL,
    `pending_jobs` INT NOT NULL,
    `failed_jobs` INT NOT NULL,
    `failed_job_ids` LONGTEXT NOT NULL,
    `options` MEDIUMTEXT,
    `cancelled_at` INT DEFAULT NULL,
    `created_at` INT NOT NULL,
    `finished_at` INT DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.password_reset_tokens (
    `email` VARCHAR(255) NOT NULL,
    `token` VARCHAR(255) NOT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`email`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

-- ---------------------------------------------------------------------
-- 4) Vistas del módulo de licencias
-- ---------------------------------------------------------------------
-- CREATE VIEW cmms_test.vw_licencias_dashboard AS
-- SELECT
--     l.id,
--     e.razon_social,
--     e.nombre_comercial,
--     p.nombre AS plan,
--     l.fecha_inicio,
--     l.fecha_vencimiento,
--     l.estado,
--     (
--         TO_DAYS(l.fecha_vencimiento) - TO_DAYS(CURDATE())
--     ) AS dias_restantes,
--     l.monto,
--     l.descuento,
--     l.moneda,
--     u.name AS vendedor
-- FROM cmms_test.licencias l
--     JOIN cmms_test.empresas e ON e.id = l.empresa_id
--     JOIN cmms_test.plans p ON p.id = l.plan_id
--     LEFT JOIN cmms_test.users u ON u.id = l.vendedor_id;

-- CREATE VIEW cmms_test.vw_licencia_detalle_costos AS
-- SELECT
--     d.licencia_id,
--     t.codigo AS tipo_usuario,
--     t.nombre AS tipo_usuario_nombre,
--     d.cantidad,
--     d.precio_unitario_aplicado,
--     (
--         d.cantidad * d.precio_unitario_aplicado
--     ) AS subtotal
-- FROM cmms_test.licencia_detalle_usuarios d
--     JOIN cmms_test.tipos_usuario t ON t.id = d.tipo_usuario_id;

-- ---------------------------------------------------------------------
-- 5) (OPCIONAL) Tabla de migraciones propia de beta
--    Requiere en beta: config/database.php -> 'migrations' => ['table' => 'beta_migrations', ...]
--    Registra las 20 migraciones como ya ejecutadas, para que `php artisan migrate`
--    no intente crear tablas que ya existen en cmms_test.
-- ---------------------------------------------------------------------
CREATE TABLE cmms_test.beta_migrations (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `migration` VARCHAR(191) NOT NULL,
    `batch` INT NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

INSERT INTO
    cmms_test.beta_migrations (`migration`, `batch`)
VALUES (
        '0001_01_01_000000_create_users_table',
        1
    ),
    (
        '0001_01_01_000001_create_cache_table',
        1
    ),
    (
        '0001_01_01_000002_create_jobs_table',
        1
    ),
    (
        '2024_01_01_000000_create_passkeys_table',
        1
    ),
    (
        '2025_08_14_170933_add_two_factor_columns_to_users_table',
        1
    ),
    (
        '2025_09_22_090000_create_empresas_table',
        1
    ),
    (
        '2025_09_22_090100_create_plans_table',
        1
    ),
    (
        '2025_09_22_090200_create_plan_benefits_table',
        1
    ),
    (
        '2025_09_22_090300_create_roles_table',
        1
    ),
    (
        '2025_09_22_090400_create_permissions_table',
        1
    ),
    (
        '2025_09_22_090500_create_role_has_permissions_table',
        1
    ),
    (
        '2025_09_22_090600_create_model_has_roles_table',
        1
    ),
    (
        '2025_09_22_090700_create_model_has_permissions_table',
        1
    ),
    (
        '2025_09_22_090800_create_tipos_usuario_table',
        1
    ),
    (
        '2025_09_22_090900_create_licencias_table',
        1
    ),
    (
        '2025_09_22_091000_create_licencia_detalle_usuarios_table',
        1
    ),
    (
        '2025_09_22_091100_create_licencia_pagos_table',
        1
    ),
    (
        '2025_09_22_091200_create_vistas_licencias',
        1
    ),
    (
        '2026_12_14_100000_add_implementacion_to_licencias_table',
        1
    ),
    (
        '2026_12_14_110000_add_implementacion_to_licencia_pagos_table',
        1
    );

-- ---------------------------------------------------------------------
-- 6) Verificación posterior
-- ---------------------------------------------------------------------
SELECT
    table_name,
    table_type,
    table_collation
FROM information_schema.tables
WHERE
    table_schema = 'cmms_test'
    AND table_name IN (
        'tipos_usuario',
        'licencias',
        'licencia_detalle_usuarios',
        'licencia_pagos',
        'passkeys',
        'sessions',
        'cache',
        'cache_locks',
        'job_batches',
        'password_reset_tokens',
        'beta_migrations',
        'vw_licencias_dashboard',
        'vw_licencia_detalle_costos'
    )
ORDER BY table_type, table_name;
-- debe devolver 13 filas

SELECT
    column_name,
    column_type,
    is_nullable
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND table_name = 'users'
    AND column_name LIKE 'two\_factor\_%';
-- 3 filas

SELECT table_name, column_name, column_type, column_default
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND (
        (table_name = 'licencias' AND column_name IN ('implementacion', 'implementacion_unica'))
        OR (table_name = 'licencia_pagos' AND column_name = 'implementacion')
    );
-- 3 filas

SELECT COUNT(*) AS migraciones_beta FROM cmms_test.beta_migrations;
-- 20

-- ---------------------------------------------------------------------
-- 7) REVERSIÓN (solo si hiciera falta; está comentada a propósito)
-- ---------------------------------------------------------------------
-- DROP VIEW  IF EXISTS cmms_test.vw_licencia_detalle_costos;
-- DROP VIEW  IF EXISTS cmms_test.vw_licencias_dashboard;
-- DROP TABLE IF EXISTS cmms_test.licencia_pagos;
-- DROP TABLE IF EXISTS cmms_test.licencia_detalle_usuarios;
-- DROP TABLE IF EXISTS cmms_test.licencias;
-- DROP TABLE IF EXISTS cmms_test.tipos_usuario;
-- DROP TABLE IF EXISTS cmms_test.passkeys;
-- DROP TABLE IF EXISTS cmms_test.sessions;
-- DROP TABLE IF EXISTS cmms_test.cache;
-- DROP TABLE IF EXISTS cmms_test.cache_locks;
-- DROP TABLE IF EXISTS cmms_test.job_batches;
-- DROP TABLE IF EXISTS cmms_test.password_reset_tokens;
-- DROP TABLE IF EXISTS cmms_test.beta_migrations;
-- ALTER TABLE cmms_test.users
--     DROP COLUMN two_factor_secret,
--     DROP COLUMN two_factor_recovery_codes,
--     DROP COLUMN two_factor_confirmed_at;

-- =====================================================================
-- 8) ACTUALIZACIÓN INCREMENTAL (2026-12-14)
--    Solo para una base que YA tenía la convivencia del 2026-12-08.
--    MySQL no admite ADD COLUMN IF NOT EXISTS: primero revisa qué falta.
-- =====================================================================

-- 8.1) ¿Qué ya existe? (columnas: 0..3 · migraciones: 0..2)
SELECT table_name, column_name
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND (
        (table_name = 'licencias' AND column_name IN ('implementacion', 'implementacion_unica'))
        OR (table_name = 'licencia_pagos' AND column_name = 'implementacion')
    );

SELECT migration
FROM cmms_test.beta_migrations
WHERE migration LIKE '2026\_12\_14\_%';

-- 8.2) Implementación en licencias (omitir si 8.1 ya la muestra)
ALTER TABLE cmms_test.licencias
    ADD COLUMN `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Costo de implementación en USD (0 = sin implementación)' AFTER `descuento`,
    ADD COLUMN `implementacion_unica` TINYINT(1) NOT NULL DEFAULT 1
        COMMENT '1 = se cobra solo en el primer pago; 0 = se cobra en cada pago (incluida en monto)' AFTER `implementacion`;

-- 8.3) Implementación en licencia_pagos (omitir si 8.1 ya la muestra)
ALTER TABLE cmms_test.licencia_pagos
    ADD COLUMN `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Parte del monto que es implementación en USD (0 = no incluye)' AFTER `monto`;

-- 8.4) Comentarios actualizados (no cambian datos ni tipos; se puede repetir)
ALTER TABLE cmms_test.licencias
    MODIFY `monto` DECIMAL(12, 2) NOT NULL
        COMMENT 'Monto por periodo: plan.monto + suma(licencia_detalle_usuarios) + implementacion (si no es unica) - descuento';

ALTER TABLE cmms_test.licencia_pagos
    MODIFY `monto` DECIMAL(12, 2) NOT NULL COMMENT 'Total cobrado: periodo + implementacion',
    MODIFY `fecha_vencimiento_anterior` DATE DEFAULT NULL
        COMMENT 'NULL = pago de venta / activación; con fecha = renovación';

-- 8.5) Registrar las migraciones en beta (se puede repetir: no duplica)
INSERT INTO cmms_test.beta_migrations (`migration`, `batch`)
SELECT m.migration, (SELECT COALESCE(MAX(batch), 0) + 1 FROM cmms_test.beta_migrations)
FROM (
    SELECT '2026_12_14_100000_add_implementacion_to_licencias_table' AS migration
    UNION ALL
    SELECT '2026_12_14_110000_add_implementacion_to_licencia_pagos_table'
) m
WHERE m.migration COLLATE utf8mb4_0900_ai_ci NOT IN (SELECT migration FROM cmms_test.beta_migrations);

-- 8.6) Reversión de esta sección (comentada a propósito)
-- ALTER TABLE cmms_test.licencia_pagos DROP COLUMN implementacion;
-- ALTER TABLE cmms_test.licencias DROP COLUMN implementacion_unica, DROP COLUMN implementacion;
-- DELETE FROM cmms_test.beta_migrations WHERE migration LIKE '2026\_12\_14\_%';
