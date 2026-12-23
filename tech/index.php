<?php
// Technical person: the stall-wise chats of his stalls. The emergency siren rings on every page of his login (assets/chat.js).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/chat.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['tech']);
$GLOBALS['CHAT_PAGE'] = true;
render_header(t('tc.menu'), 'chat');
if (!chat_ready()) echo '<div class="alert alert-error">' . e(t('tc.sql')) . '</div>'; else { echo '<p class="muted small">🔔 ' . e(t('tc.push_note')) . '</p>'; render_chat_page(false); }
render_footer();
