<?php
// Prints the Argon2id hash of the password read from standard input; the installer uses it for the admin user.
// FILE: tools/hash.php
declare(strict_types=1);

echo password_hash(trim((string) fgets(STDIN)), PASSWORD_ARGON2ID);
