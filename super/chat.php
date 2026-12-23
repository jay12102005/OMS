<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/chat.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['super_admin']);
$GLOBALS['CHAT_PAGE'] = true;
render_header(t('tc.menu'), 'chat');
if (!chat_ready()) echo '<div class="alert alert-error">' . e(t('tc.sql')) . '</div>'; else render_chat_page();
render_footer();
