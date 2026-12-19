<?php

namespace App\Http\Controllers\Admin\User;

use App\Enums\Post\AutoTestReactionStatus;
use App\Enums\User\UserType;
use App\Models\Post;
use App\Models\User;
use App\Services\TestContent\BulkTestAccountFollowPublisher;
use App\Support\Views\Flash;
use Illuminate\Http\Request;
use App\Enums\User\ASRStatus;
use App\Services\Ad\AdRewardService;
use App\Http\Controllers\Controller;
use App\Actions\User\DeleteUserAction;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    private $filters = [];

    public function index(Request $request)
    {
        $type = $request->string('type')->value;
        $type = in_array($type, ['all', 'author', 'reader']) ? $type : 'all';

        $this->filters = [
            'search' => $request->string('search')->value,
            'type' => $type,
        ];

        $users = User::onboarded()->when((! empty($this->filters['search'])), function ($query) {
            $query->where(function($query) {
                $query->where('first_name', 'like', "%{$this->filters['search']}%")
                ->orWhere('last_name', 'like', "%{$this->filters['search']}%")
                ->orWhere('username', 'like', "%{$this->filters['search']}%")
                ->orWhere('bio', 'like', "%{$this->filters['search']}%")
                ->orWhere('email', 'like', "%{$this->filters['search']}%");
            });
        })->when(($this->filters['type'] != 'all'), function ($query) {
            $query->where('type', ($this->filters['type'] == 'author') ? UserType::AUTHOR : UserType::READER);
        })->latest()->paginate(10);

        return view('admin::users.index.index', [
            'users' => $users,
            'filters' => $this->filters,
        ]);
    }

    public function show(int $userId, BulkTestAccountFollowPublisher $testFollowerPublisher)
    {
        $userData = $this->fetchUserById($userId);

        $authorshipRequest = $userData->authorshipRequest()->pending()->first();

        return view('admin::users.show.index', [
            'userData' => $userData,
            'authorshipRequest' => $authorshipRequest,
            'testFollowerPool' => $testFollowerPublisher->availableTestFollowerPoolFor($userData),
            'testFollowerCount' => $testFollowerPublisher->currentTestFollowerCountFor($userData),
        ]);
    }

    public function wallet(int $userId)
    {
        $userData = $this->fetchUserById($userId);

        return view('admin::users.wallet.index', [
            'userData' => $userData
        ]);
    }

    public function destroy(int $userId)
    {
        $userData = $this->fetchUserById($userId);

        if(me()->id == $userData->id) {
            return redirect()->route('admin.users.index')->with('flashMessage', (new Flash(content: __('admin/flash.user.delete_self')))->get());
        }

        (new DeleteUserAction($userData))->execute();

        return redirect()->route('admin.users.index')->with('flashMessage', (new Flash(content: __('admin/flash.user.delete_success')))->get());
    }

    public function authorize(int $userId)
    {
        $userData = $this->fetchUserById($userId);

        $userData->update([
            'type' => UserType::AUTHOR,
        ]);

        $userData->authorshipRequest()->delete();

        return redirect()->route('admin.users.show', $userId)->with('flashMessage', (new Flash(content: __('admin/flash.user.authorize_success')))->get());
    }

    public function unauthorize(int $userId)
    {
        $userData = $this->fetchUserById($userId);

        $userData->update([
            'type' => UserType::READER,
        ]);

        return redirect()->route('admin.users.show', $userId)->with('flashMessage', (new Flash(content: __('admin/flash.user.unauthorize_success')))->get());
    }

    public function rejectAuthorization(int $userId)
    {
        $userData = $this->fetchUserById($userId);

        $userData->update([
            'type' => UserType::READER,
        ]);

        $userData->authorshipRequest()->update([
            'status' => ASRStatus::REJECTED
        ]);

        return redirect()->route('admin.users.show', $userId)->with('flashMessage', (new Flash(content: __('admin/flash.user.authorize_reject')))->get());
    }

    public function verify(int $userId)
    {
        $userData = $this->fetchUserById($userId);

        $userData->update([
            'verified' => true,
            'verified_at' => now(),
        ]);

        app(AdRewardService::class)->grantCurrentMonth($userData->refresh());

        return redirect()->route('admin.users.show', $userId)->with('flashMessage', (new Flash(content: __('admin/flash.user.verify_success')))->get());
    }

    public function unverify(int $userId)
    {
        $userData = $this->fetchUserById($userId);

        $userData->update([
            'verified' => false,
            'verified_at' => null,
        ]);

        $adRewardService = app(AdRewardService::class);
        $adRewardService->freezeCurrentMonth($userData->refresh());
        $adRewardService->pauseRewardOnlyAdsWithoutCash($userData);

        return redirect()->route('admin.users.show', $userId)->with('flashMessage', (new Flash(content: __('admin/flash.user.unverify_success')))->get());
    }

    public function syncTestFollowers(Request $request, int $userId, BulkTestAccountFollowPublisher $testFollowerPublisher)
    {
        $userData = $this->fetchUserById($userId);
        $availablePool = $testFollowerPublisher->availableTestFollowerPoolFor($userData);
        $validated = $request->validate([
            'test_followers' => ['required', 'integer', 'min:0', 'max:'.$availablePool],
        ]);
        $summary = $testFollowerPublisher->syncExactFollowersForUser($userData, (int) $validated['test_followers']);
        $message = "Test followers synced for @{$userData->username}: {$summary['current']} active .test followers set ({$summary['added']} added, {$summary['promoted']} promoted, {$summary['removed']} removed).";

        return redirect()->route('admin.users.show', $userId)->with('flashMessage', (new Flash(content: $message))->get());
    }

    public function updateAutoTestReactions(Request $request, int $userId)
    {
        abort_if(app()->environment('staging'), 404);

        DB::transaction(function () use ($request, $userId): void {
            $user = User::onboarded()->lockForUpdate()->findOrFail($userId);
            abort_unless($user->canUseAutoTestReactions(), 403);

            $available = User::activeTestAccounts()->whereKeyNot($user->id)->count();
            $validated = $request->validate([
                'auto_test_reactions_per_post' => ['required', 'integer', 'min:0', 'max:'.$available],
            ]);

            $target = (int) $validated['auto_test_reactions_per_post'];
            $user->update(['auto_test_reactions_per_post' => $target]);

            if ($target === 0) {
                Post::query()->where('user_id', $user->id)
                    ->whereIn('auto_test_reactions_status', [AutoTestReactionStatus::PENDING, AutoTestReactionStatus::FAILED])
                    ->update(['auto_test_reactions_status' => AutoTestReactionStatus::CANCELLED]);
            }
        }, 3);

        return redirect()->route('admin.users.show', $userId)->with('flashMessage', (new Flash(
            content: __('admin/users.auto_test_reactions.saved'),
        ))->get());
    }

    private function fetchUserById(int $userId)
    {
        return User::onboarded()->findOrFail($userId);
    }
}
