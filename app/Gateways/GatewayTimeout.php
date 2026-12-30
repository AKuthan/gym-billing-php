<?php

declare(strict_types=1);

namespace App\Gateways;

use RuntimeException;

final class GatewayTimeout extends RuntimeException {}
