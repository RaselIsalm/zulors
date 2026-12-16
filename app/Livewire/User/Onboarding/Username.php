<?php

namespace App\Livewire\User\Onboarding;

use App\Enums\User\UserStatus;
use App\Events\User\Auth\UserSignupCompletedEvent;
use App\Livewire\User\Onboarding\Base\OnboardingBase;
use App\Models\Onboard;
use App\Models\User;
use App\Services\Relations\FollowService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class Username extends OnboardingBase
{
    public string $username;
    public string $password;
    public $isAvailable = null;
	public int $stepIndex;
    public array $stepData;

    public function mount()
    {
        $this->username = me()->username;
        $this->password = '';
    }

    public function render()
    {
        return view('livewire.user.onboarding.username');
    }

    public function checkAvailability()
    {
        if(Str::length($this->username) >= 1) {
            $this->isAvailable = (User::where('username', $this->username)->exists() != true);
        }
    }

    public function updatedUsername()
    {
        $this->reset('isAvailable');

        $this->checkAvailability();
    }

    public function submitForm()
    {
        $this->validate(rules: [
            'username' => ['required', 'string', 'max:32', 'regex:/^[a-zA-Z0-9._]+$/', Rule::unique('users', 'username')->ignore(me()->id)],
            'password' => ['nullable', Rule::requiredIf(config('user.require.password')), 'string', 'min:8', 'max:62']
        ], attributes: [
            'username' => __('labels.username'),
            'password' => __('labels.password'),
        ], messages: [
            'username.regex' => 'The username can only contain letters, numbers, underscores, and dots.',
        ]);

        $user = me();

        $randomPassword = Str::password(20);

        DB::transaction(function() use ($randomPassword, $user) {
            $user->updateQuietly([
                'username' => $this->username,
                'password' => (config('user.require.password')) ? bcrypt($this->password) : $randomPassword,
                'status' => UserStatus::ACTIVE,
            ]);

            Onboard::query()->where('user_id', $user->id)->delete();
        });

        // WebView can register its push token before signup completes. Sanctum
        // records the old password hash then, so update this session after
        // setting the password without changing the browser's session ID.
        session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()));

        $this->makeFollowList();

        event(new UserSignupCompletedEvent($user));

        return redirect()->intended(route('user.desktop.index'));
    }

    private function makeFollowList()
    {
        try {
            $followList = config('user.auto_follow_list');

            if(empty($followList)) {
                return false;
            }

            $followList = explode(',', $followList);

            $followList = User::active()->whereIn('username', $followList)->get();

            if($followList->isNotEmpty()) {
                foreach($followList as $userData) {
                    (new FollowService(me(), $userData))->follow();
                }
            }

            return true;
        } catch (Throwable $th) {
            logger()->error('Error making follow list on onboard.', [
                'error' => $th->getMessage(),
                'followList' => $followList
            ]);

            return false;
        }
    }
}
