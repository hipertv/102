<?php
http_response_code(410);
header('Content-Type: application/json');
echo '{"ok":false,"error":"Use o webhook da integração configurada."}';
