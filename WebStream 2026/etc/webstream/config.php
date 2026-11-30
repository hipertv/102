<?php
declare(strict_types=1);
if (getenv('WEBSTREAM_APP_SECRET') !== false) define('PANEL_APP_SECRET', getenv('WEBSTREAM_APP_SECRET'));
if (getenv('WS_EVOLUTION_URL') !== false) define('WS_EVOLUTION_URL', getenv('WS_EVOLUTION_URL'));
if (getenv('WS_EVOLUTION_API_KEY') !== false) define('WS_EVOLUTION_API_KEY', getenv('WS_EVOLUTION_API_KEY'));
