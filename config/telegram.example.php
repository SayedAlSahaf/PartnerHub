<?php
// Copy outside the web root and load it through config/telegram.php.
putenv('PH_TELEGRAM_TOKEN=REPLACE_WITH_BOT_TOKEN');
putenv('PH_TELEGRAM_USERNAME=hushmabot');
putenv('PH_TELEGRAM_CHAT_ID=-1001234567890');
putenv('PH_TELEGRAM_APPROVERS={"123456789":1}');
putenv('PH_TELEGRAM_SUBMITTERS=');
putenv('PH_TELEGRAM_WEBHOOK_SECRET=REPLACE_WITH_RANDOM_SECRET');
