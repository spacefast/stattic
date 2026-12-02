<?php
/**
 * Account field: app user or Space member, and its status (lib/users.php, `sp_account`).
 *
 * @package SpacePress_Admin
 */

return array(
	'type'          => 'text',
	'label'         => __( 'Account', 'spacepress-admin' ),
	'enableSorting' => false,
	'enableHiding'  => true,
	'readOnly'      => true,
	'elements'      => array(
		array(
			'value' => 'app',
			'label' => __( 'App user', 'spacepress-admin' ),
		),
		array(
			'value' => 'member',
			'label' => __( 'Space member', 'spacepress-admin' ),
		),
	),
	'filterBy'      => array(
		'operators' => array( 'is' ),
	),
);
