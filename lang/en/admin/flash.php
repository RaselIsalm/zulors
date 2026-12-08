<?php

return [
    'cache' => [
		'reset' => 'Cache reset successfully!',
	],
	'user' => [
		'delete_success' => 'User deleted successfully!',
		'delete_self' => 'You cannot delete your own account!',
		'authorize_success' => 'User authorized successfully!',
		'unauthorize_success' => 'User unauthorized successfully!',
		'authorize_reject' => 'Request is rejected successfully!',
		'verify_success' => 'User verified successfully!',
		'unverify_success' => 'User unverified successfully!',
		'wallet_balance_success' => 'Wallet balance updated to :amount successfully!',
	],
	'post' => [
		'delete_success' => 'Post deleted successfully!',
		'pin_success' => 'Post pinned successfully!',
		'unpin_success' => 'Post unpinned successfully!',
	],
	'ad' => [
		'delete_success' => 'Ad deleted successfully!',
		'approve_success' => 'Ad approved successfully!',
		'approve_waiting_for_funds' => 'Ad approved. Delivery will start when the advertiser adds funds.',
		'approval_blocked_creative' => 'The ad was not approved because its creative is unavailable for one or more selected placements. The advertiser was asked to update it.',
		'reject_success' => 'Ad rejected successfully!',
		'changes_requested_success' => 'Changes requested. The advertiser has been notified.',
	],
	'story' => [
		'delete_success' => 'Story deleted successfully!',
	],
	'product' => [
		'delete_success' => 'Product deleted successfully!',
		'approve_success' => 'Product approved successfully!',
		'reject_success' => 'Product rejected successfully!',
	],
	'jobs' => [
		'approved_success' => 'Job approved successfully!',
		'rejected_success' => 'Job rejected successfully!',
		'deleted_success' => 'Job deleted successfully!',
	],
	'email_testing' => [
		'send_success' => 'Test email sent successfully!',
	],
	'report' => [
		'deleted_success' => 'Report deleted successfully!',
		'ignored_success' => 'Report is marked as ignored successfully!',
		'processed_success' => 'Report is marked as processed successfully!',
	],
	'lang' => [
		'disable_default_lang' => 'You cannot disable the default language!',
		'disable_lang_success' => 'Language disabled successfully!',
		'enable_lang_success' => 'Language enabled successfully!',
		'make_default_lang_success' => 'Language (:lang) set as default successfully!',
		'create_lang_success' => 'Language (:lang) created successfully!',
		'delete_default_lang' => 'You cannot delete the default language!',
		'delete_permanent_lang' => 'You cannot delete a permanent language. Only: (:locales) are permanent. Please disable it instead!',
		'delete_lang_success' => 'Language deleted successfully!',
	],
	'ban' => [
		'delete_success' => 'Ban deleted successfully! Please reset cache to make changes effective.',
	],
	'category' => [
		'create_success' => 'Category created successfully!',
		'update_success' => 'Category updated successfully!',
		'delete_success' => 'Category deleted successfully!',
	],
	'page' => [
		'update_success' => 'Page updated successfully!',
	],
	'chat' => [
		'delete_success' => 'Chat deleted successfully!',
	],
	'config' => [
        'settings_success' => 'Settings updated successfully!',
	],
	'cashout' => [
		'deleted_success' => 'Cashout request deleted successfully!',
		'marked_as_paid_success' => 'Cashout request marked as paid successfully!',
		'rejected_success' => 'Cashout request rejected successfully!',
	],
];
