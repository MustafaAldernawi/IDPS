<?php
/** Narrow runtime grants after migrations. Never grants privileges outside idps_dev or the separate idps_demo. */
$database=getenv('IDPS_SETUP_DATABASE')?:'idps_dev';
if(!in_array($database,['idps_dev','idps_demo'],true)){throw new RuntimeException('Unexpected database');}
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4',getenv('IDPS_SETUP_USER')?:'root',getenv('IDPS_SETUP_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
try { $pdo->exec("REVOKE SELECT, INSERT, UPDATE, DELETE ON $database.* FROM 'idps_app'@'127.0.0.1'"); } catch (PDOException $error) { if (($error->errorInfo[1] ?? null) !== 1141) { throw $error; } }
$tables=$pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$database'")->fetchAll(PDO::FETCH_COLUMN);
foreach($tables as $table){if(!preg_match('/^[a-z0-9_]+$/',$table)){throw new RuntimeException('Unexpected table');}$privileges=in_array($table,['audit_logs','approval_actions','role_versions','daily_report_approvals'])?'SELECT, INSERT':'SELECT, INSERT, UPDATE, DELETE';$pdo->exec("GRANT $privileges ON $database.`$table` TO 'idps_app'@'127.0.0.1'");}
echo "Runtime privileges limited to existing IDPS tables; audit/approval update and delete not granted.\n";
