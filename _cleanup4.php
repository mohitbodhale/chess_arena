<?php
foreach (['_repro_swiss.php','_repair_c1.php','_inspect_c1.php','_inspect_c1b.php','_recreate_testdb.php'] as $f) {
    if (file_exists(__DIR__ . '/' . $f)) {
        unlink(__DIR__ . '/' . $f);
        echo "removed $f\n";
    }
}
echo "done\n";
