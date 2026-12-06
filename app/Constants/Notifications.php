<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

namespace App\Constants;

class Notifications
{
	public const FOLLOWED_REQUESTED = 'user.followed-requested';
	public const FOLLOWED = 'user.followed';
	public const FOLLOW_ACCEPTED = 'user.follow-accepted';


	public const POST_COMMENTED = 'post.commented';
	public const POST_MENTIONED = 'post.mentioned';
	public const POST_REACTED = 'post.reacted';

	public const COMMENT_REACTED = 'comment.reacted';
	public const COMMENT_MENTIONED = 'comment.mentioned';

	public const STORY_MENTIONED = 'story.mentioned';
	public const STORY_LIKED = 'story.liked';

	public const CHAT_MESSAGE_RECEIVED = 'chat.message-received';
	public const CALL_INCOMING = 'call.incoming';
	public const CALL_MISSED = 'call.missed';
	public const CALL_CANCEL = 'call.cancel';

	// Important notifications
		public const ACCOUNT_LINKED = 'important.account-linked';
		public const AD_RENEWAL_FUNDS_LOW = 'important.ad-renewal-funds-low';
		public const CAMPAIGN_REVIEW_DECISION = 'important.campaign-review-decision';
		public const WALLET_DEPOSIT = 'important.wallet-deposit';
		public const PAYMENT_RECEIVED = 'important.payment-received';
		public const PRODUCT_APPROVED = 'important.product-approved';
		public const PRODUCT_REJECTED = 'important.product-rejected';
		public const JOB_APPROVED = 'important.job-approved';
		public const JOB_REJECTED = 'important.job-rejected';
		public const STORY_EXPIRED = 'important.story-expired';
	
	public static function importantTypes(): array
	{
		return [
				self::ACCOUNT_LINKED,
				self::WALLET_DEPOSIT,
				self::AD_RENEWAL_FUNDS_LOW,
				self::CAMPAIGN_REVIEW_DECISION,
				self::PAYMENT_RECEIVED,
				self::PRODUCT_APPROVED,
				self::PRODUCT_REJECTED,
				self::JOB_APPROVED,
				self::JOB_REJECTED,
				self::STORY_EXPIRED
			];
	}

	public static function mentionableTypes(): array
	{
		return [
			self::POST_MENTIONED,
			self::COMMENT_MENTIONED,
			self::STORY_MENTIONED
		];
	}
}
