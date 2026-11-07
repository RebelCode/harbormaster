<?php

defined( 'ABSPATH' ) || exit;

// WPVibe approval-log operation (the command before the first colon) => ability name here.
// WPVibe's own tool names live on its hosted service, so only logged commands can be mapped.

return array(
	'post create'         => 'mcp-ai-agent/create-post',
	'post update'         => 'mcp-ai-agent/update-post',
	'post delete'         => 'mcp-ai-agent/trash-post',
	'term create'         => 'mcp-ai-agent/create-term',
	'term update'         => 'mcp-ai-agent/update-term',
	'option add'          => 'mcp-ai-agent/update-settings',
	'option update'       => 'mcp-ai-agent/update-settings',
	'option patch'        => 'mcp-ai-agent/update-settings',
	'option delete'       => 'mcp-ai-agent/update-settings',
	'comment approve'     => 'mcp-ai-agent/moderate-comment',
	'comment unapprove'   => 'mcp-ai-agent/moderate-comment',
	'comment spam'        => 'mcp-ai-agent/moderate-comment',
	'comment unspam'      => 'mcp-ai-agent/moderate-comment',
	'comment trash'       => 'mcp-ai-agent/moderate-comment',
	'comment untrash'     => 'mcp-ai-agent/moderate-comment',
	'comment delete'      => 'mcp-ai-agent/moderate-comment',
);
