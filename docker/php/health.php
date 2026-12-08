<?php

// Healthcheck FastCGI minimal quand aucun service n'est sélectionné.
http_response_code(200);
header('Content-Type: text/plain');
echo "ok\n";
