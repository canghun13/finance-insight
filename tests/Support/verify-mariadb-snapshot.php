<?php
// Explicitly targets the empty, dedicated restore-test schema only.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
$name = 'canghun13_finance_insight_restore_test';
if ((int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$name])->n !== 0) throw new RuntimeException('restore database is not empty');
$config = $db->getConfig();
$config['database'] = $name;
$dir = sys_get_temp_dir().'/fi-snapshot-'.bin2hex(random_bytes(12));
if (! mkdir($dir, 0700)) throw new RuntimeException('temp directory');
$table = 'fixture_'.bin2hex(random_bytes(8));
$created = false;
try {
    $db->statement("CREATE TABLE `$name`.`$table` (value INT NOT NULL) ENGINE=InnoDB");
    $created = true;
    $db->statement("INSERT INTO `$name`.`$table` VALUES (42)");
    $python = <<<'PY'
import importlib.util, json, sys
def load(path):
    spec = importlib.util.spec_from_file_location('worker', path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module
config = json.load(sys.stdin)
load('scripts/backup-snapshot.py').snapshot_mariadb(sys.argv[1], config, 10485760, 60)
load('scripts/compress-backup.py').compress(sys.argv[1])
PY;
    $process = new Symfony\Component\Process\Process(['python3', '-c', $python, $dir.'/fixture.sql'], base_path());
    $process->setInput(json_encode(['database'=>$name, 'host'=>$config['host'], 'port'=>$config['port'], 'username'=>$config['username'], 'password'=>$config['password']], JSON_THROW_ON_ERROR));
    $process->setTimeout(90);
    $process->mustRun();
    $sql = gzdecode(file_get_contents($dir.'/fixture.sql.gz'));
    if (! is_string($sql) || ! str_contains($sql, $table)) throw new RuntimeException('archive invalid');
    $db->statement("DROP TABLE `$name`.`$table`");
    $created = false;
    $restore = new Symfony\Component\Process\Process(['mysql', '--no-defaults', '--host='.$config['host'], '--port='.$config['port'], '--user='.$config['username'], $name], base_path(), ['MYSQL_PWD' => $config['password']]);
    $restore->setInput($sql);
    $restore->setTimeout(60);
    $restore->mustRun();
    $created = true;
    if ((int) $db->selectOne("SELECT value FROM `$name`.`$table`")->value !== 42) throw new RuntimeException('restore mismatch');
    echo "dump, compression and isolated restore passed\n";
} finally {
    $db->statement("DROP TABLE IF EXISTS `$name`.`$table`");
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($dir);
}
