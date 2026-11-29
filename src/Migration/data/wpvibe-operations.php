<?php

defined( 'ABSPATH' ) || exit;

// WPVibe approval-log operation (the command before the first colon) => ability name here.
// WPVibe's own tool names live on its hosted service, so only logged commands can be mapped.

return array(
	'post create'         => 'harbormaster/create-post',
	'post update'         => 'harbormaster/update-post',
	'post delete'         => 'harbormaster/trash-post',
	'term create'         => 'harbormaster/create-term',
	'term update'         => 'harbormaster/update-term',
	'option add'          => 'harbormaster/update-settings',
	'option update'       => 'harbormaster/update-settings',
	'option patch'        => 'harbormaster/update-settings',
	'option delete'       => 'harbormaster/update-settings',
	'comment approve'     => 'harbormaster/moderate-comment',
	'comment unapprove'   => 'harbormaster/moderate-comment',
	'comment spam'        => 'harbormaster/moderate-comment',
	'comment unspam'      => 'harbormaster/moderate-comment',
	'comment trash'       => 'harbormaster/moderate-comment',
	'comment untrash'     => 'harbormaster/moderate-comment',
	'comment delete'      => 'harbormaster/moderate-comment',
);
