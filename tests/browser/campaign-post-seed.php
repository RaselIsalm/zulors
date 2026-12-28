<?php
require __DIR__.'/ad-builder-bootstrap.php';

$author = Tests\Support\AdBuilderFixtures::createUser('engagement-fixture-author');
for ($index = 0; $index < 8; $index++) {
    $author->posts()->create(['status' => 'active', 'type' => 'text', 'content' => "Fixture post $index"]);
}
$post = $author->posts()->create(['status' => 'active', 'type' => 'video', 'content' => 'Original engagement fixture',
    'views_count' => 41]);
$asset = ['type' => 'video', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'vertical.mp4',
    'thumbnail_path' => 'vertical.png', 'thumbnail_disk' => 'public', 'extension' => 'mp4',
    'mime' => 'video/mp4', 'visibility' => 'visible', 'metadata' => ['duration_seconds' => 4, 'aspect_ratio' => 9/16]];
$post->media()->create([...$asset, 'source_path' => 'original.mp4']);
$ad = $author->advertising()->create(['source_type' => 'creative', 'source_post_id' => null,
    'status' => 'published', 'approval' => 'pending', 'reviewed_post_snapshot' => false, 'type' => 'video',
    'title' => 'Reviewed campaign engagement fixture', 'content' => 'Approved campaign caption',
    'total_budget' => 20, 'price_per_view' => .02, 'placement_flags' => ['feed','reels','sidebar'],
    'target_url' => 'https://example.com/', 'cta_type' => getenv('CAMPAIGN_NO_CTA') === '1' ? 'NO_BUTTON' : 'VISIT_WEBSITE', 'cta_text' => 'Visit website',
    'frequency_cap' => 20]);
$campaignAsset = $ad->media()->create($asset);
$mediaId = 'media-'.$campaignAsset->id;
$ad->update(['reels_media_id' => $campaignAsset->id, 'creative_manifest' => [
    'items' => [['id' => $mediaId, 'media_id' => $campaignAsset->id, 'reels_only' => false]],
    'reels_id' => $mediaId,
]]);
$ad->update(['approval' => 'approved']);
$post = $ad->fresh()->engagementPost;
echo json_encode(['post' => $post->id, 'hash' => $post->hash_id, 'ad' => $ad->id]);
