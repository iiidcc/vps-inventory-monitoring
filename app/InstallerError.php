<?php
declare(strict_types=1);

namespace App;

/** Only static, deliberately public messages cross the setup boundary. */
final class InstallerError extends \RuntimeException {}
