<?php
foreach (['_ping.php','_probe_sizes.php','_seed_rapid.php','_inspect_tree.php','_verify_tree_page.php','_verify_names.php','_cleanup_scratch.php'] as $f) {
    if (file_exists(__DIR__ . '/' . $f)) {
        unlink(__DIR__ . '/' . $f);
        echo "removed $f\n";
    }
}
echo "done\n";
