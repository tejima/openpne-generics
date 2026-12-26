<?php

namespace App\Features\Priv8Manager;

use RuntimeException;

/** priv8: 管理人が変えられなかった（manager-ask）。message はそのまま会話に出す */
class ManagerRefused extends RuntimeException {}
