<?php
// Setup is complete and the installer is permanently disabled.
// The full installer source is kept offline in setup/install.php.source — it is never deployed.
http_response_code(410);
echo 'Setup is disabled.';
