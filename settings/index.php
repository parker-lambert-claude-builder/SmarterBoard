<?php
/** Settings: the first section, Email. Email and Storage are the sections; they share one left column. */
declare(strict_types=1);
require_once __DIR__ . '/../src/page.php';
header('Location: ' . mb_base_path() . 'email/', true, 303);
