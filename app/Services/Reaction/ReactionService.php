<?php

namespace App\Services\Reaction;

use Throwable;
use App\Models\Reaction;
use InvalidArgumentException;
use Illuminate\Database\Eloquent\Model;
use App\Services\Reaction\Interfaces\ReactionServiceInterface;

class ReactionService implements ReactionServiceInterface
{
	private $reactable;
	private $userId;
	private $unifiedId;
	private bool $lockingReads = false;

	public function useLockingReads(): self
	{
		$this->lockingReads = true;

		return $this;
	}

	public function setUnifiable(string $unifiedId): self
	{
		$this->unifiedId = $unifiedId;

		return $this;
	}

	public function setReactable(Model $reactable): self
	{
		$this->reactable = $reactable;

		return $this;
	}

	public function setUserId(int $id): self
	{
		$this->userId = $id;

		return $this;
	}

	public function handleReaction(): bool
	{
        if ($this->reactable instanceof \App\Models\Post) {
            return \Illuminate\Support\Facades\DB::transaction(function () {
                $post = \App\Models\Post::whereKey($this->reactable->id)->lockForUpdate()->firstOrFail();
                if (! $post->reaction_memberships_ready_at) app(PostReactionMemberships::class)->rebuild($post);
                $this->lockingReads = true;
                return $this->applyReaction();
            }, 3);
        }
        return $this->applyReaction();
	}

	private function applyReaction(): bool
	{
		try {
			$this->validateReaction();
			
			$reactionData = $this->reactionQuery()->where('unified_id', $this->unifiedId)->first();

            if($reactionData) {
                return $this->toggleReaction($reactionData);
            }
            else{
                $this->addNewReaction();

				$this->undoOtherReactions();

				return true;
            }
		}
		catch (Throwable $th) {
			throw $th;
		}
	}

	private function addNewReaction()
	{
		$this->reactable->reactions()->create([
			'unified_id' => $this->unifiedId,
			'users' => [$this->userId],
			'reactions_count' => 1
		]);
	}

	private function reactionQuery()
	{
		$query = $this->reactable->reactions();
		// The Messenger controller holds the parent chat/message lock. Under
		// MySQL REPEATABLE READ, consistent reads could still see the snapshot
		// from before that lock was acquired; locking reads see the committed row.
		if ($this->lockingReads) $query->lockForUpdate();

		return $query;
	}

	private function toggleReaction(Reaction $reactionData)
	{
		$reactedUsers = collect($reactionData['users']);

		if($reactedUsers->contains(me()->id)) {
			$reactionData['users'] = $reactedUsers->filter(function ($userId) {
				return $userId !== $this->userId;
			})->toArray();

			if(empty($reactionData['users'])) {
				$reactionData->delete();
			}
			else{
				$reactionData->reactions_count = count($reactionData['users']);
				$reactionData->save();
			}

			return false;
		}
		else{
			$reactedUsers->add($this->userId);

			$reactionData['users'] = $reactedUsers->toArray();
			$reactionData->reactions_count = count($reactionData['users']);
			$reactionData->save();

			$this->undoOtherReactions();

			return true;
		}
	}

	private function undoOtherReactions()
	{
		if(empty(config('post.reactions.allow_multiple_reactions'))) {
			$otherReactions = $this->reactionQuery()->whereNot('unified_id', $this->unifiedId)->get();
	
			if(! $otherReactions->isEmpty()) {
				$otherReactions->each(function($item) {
					$reactedUsers = collect($item['users']);
	
					if($reactedUsers->contains(me()->id)) {
						$item['users'] = $reactedUsers->filter(function ($userId) {
							return $userId !== $this->userId;
						})->toArray();
	
						if(empty($item['users'])) {
							$item->delete();
						}
						else{
							$item->reactions_count = count($item['users']);
							$item->save();
						}
					}
				});
			}
		}
	}

	private function validateReaction()
	{
		$reactionImagePath = public_path("assets/emoji/img-apple-64/{$this->unifiedId}.png");

		if(! file_exists($reactionImagePath)) {
			throw new InvalidArgumentException("Reaction Unified ID is invalid. At path: {$reactionImagePath}");
		}
	}
}
