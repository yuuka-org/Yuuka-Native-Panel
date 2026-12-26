<?php
declare(strict_types=1);
// Aplikasi Python: halaman yang sama dengan Node.js Apps (PM2, domain, SSL,
// env, worker, log, git, backup), difilter ke runtime "python".
const YP_APP_RUNTIME = 'python';
require __DIR__ . '/nodejs.php';
