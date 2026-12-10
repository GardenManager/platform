<?php

declare(strict_types=1);

header('Content-Type: text/plain');
printf("host=%s\nproto=%s\n", $_SERVER['HTTP_HOST'] ?? '', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
