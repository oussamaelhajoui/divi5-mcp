<?php
// A forced check while the release location answers nonsense.
$info = Divi5Mcp\Wp\Updater::remote(true);
echo 'known:' . ($info['version'] ?? 'none');
