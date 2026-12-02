<?php

declare(strict_types=1);

/*
 * For the web host's health check (render.yaml): answers "ok" when the web server and PHP are
 * running. It reads no settings and no data, so frequent checks cost the database nothing.
 */

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo "ok\n";
