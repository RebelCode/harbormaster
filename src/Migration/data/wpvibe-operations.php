<?php

defined( 'ABSPATH' ) || exit;

// WPVibe approval-log operation (the command before the first colon) => ability name here.
// WPVibe's own tool names live on its hosted service, so only logged commands can be mapped.

return array(
	'post create'         => 'site-switchboard/create-post',
	'post update'         => 'site-switchboard/update-post',
	'post delete'         => 'site-switchboard/trash-post',
	'term create'         => 'site-switchboard/create-term',
	'term update'         => 'site-switchboard/update-term',
	'option add'          => 'site-switchboard/update-settings',
	'option update'       => 'site-switchboard/update-settings',
	'option patch'        => 'site-switchboard/update-settings',
	'option delete'       => 'site-switchboard/update-settings',
	'comment approve'     => 'site-switchboard/moderate-comment',
	'comment unapprove'   => 'site-switchboard/moderate-comment',
	'comment spam'        => 'site-switchboard/moderate-comment',
	'comment unspam'      => 'site-switchboard/moderate-comment',
	'comment trash'       => 'site-switchboard/moderate-comment',
	'comment untrash'     => 'site-switchboard/moderate-comment',
	'comment delete'      => 'site-switchboard/moderate-comment',
);
