@extends('documentLayout::index')

@section('pageContent')
    <main class="mx-auto max-w-2xl px-4 py-10">
        <section class="rounded-2xl border border-bord-pr bg-fill-fv p-6 md:p-8">
            <p class="mb-2 text-lab-sc">{{ __('Sponsored by :advertiser', ['advertiser' => $ad->user?->name ?? config('app.name')]) }}</p>
            <h1 class="mb-3 text-2xl font-semibold text-lab-pr2">{{ $ad->display_title ?: __('Get in touch') }}</h1>
            @if(filled($ad->display_content))
                <p class="mb-6 whitespace-pre-line text-lab-pr">{{ $ad->display_content }}</p>
            @endif

            @if($submitted || session('lead-submitted'))
                <div class="rounded-xl border border-bord-pr p-5" role="status">
                    <h2 class="mb-2 text-lg font-semibold text-lab-pr2">{{ __('Thank you. Your details were sent.') }}</h2>
                    <p class="text-lab-sc">{{ __('The advertiser can follow up using the contact details you shared.') }}</p>
                </div>
            @else
                <form method="POST" action="{{ route('ads.leads.submit', $ad) }}" class="space-y-5" autocomplete="on">
                    @csrf
                    <input type="hidden" name="delivery_id" value="{{ $delivery->delivery_id }}">
                    <div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
                        <label for="lead-website">{{ __('Leave this field empty') }}</label>
                        <input id="lead-website" name="website" type="text" tabindex="-1" autocomplete="off">
                    </div>
                    <div>
                        <label class="mb-2 block font-medium text-lab-pr2" for="lead-name">{{ __('Name') }} *</label>
                        <input class="w-full rounded-xl border border-bord-pr bg-fill-pr px-4 py-3 text-lab-pr2" id="lead-name" name="name" type="text" maxlength="120" autocomplete="name" required>
                        @error('name') <p class="mt-1 text-sm text-err-pr" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-2 block font-medium text-lab-pr2" for="lead-email">{{ __('auth.email') }} *</label>
                        <input class="w-full rounded-xl border border-bord-pr bg-fill-pr px-4 py-3 text-lab-pr2" id="lead-email" name="email" type="email" maxlength="254" autocomplete="email" required>
                        @error('email') <p class="mt-1 text-sm text-err-pr" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-2 block font-medium text-lab-pr2" for="lead-phone">{{ __('Phone (optional)') }}</label>
                        <input class="w-full rounded-xl border border-bord-pr bg-fill-pr px-4 py-3 text-lab-pr2" id="lead-phone" name="phone" type="tel" maxlength="40" autocomplete="tel">
                        @error('phone') <p class="mt-1 text-sm text-err-pr" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <label class="flex items-start gap-3 text-sm text-lab-sc">
                        <input class="mt-1" type="checkbox" name="consent" value="1" required>
                        <span>{{ __('I agree to share these details with :advertiser so they can follow up about this offer.', ['advertiser' => $ad->user?->name ?? config('app.name')]) }} <a class="text-lab-link underline" href="{{ route('document.privacy.public') }}" target="_blank" rel="noopener">{{ __('Privacy policy') }}</a>.</span>
                    </label>
                    @error('consent') <p class="text-sm text-err-pr" role="alert">{{ __('Please agree before sending your details.') }}</p> @enderror
                    <x-ui.buttons.pill width="w-full" variant="accent" type="submit" btnText="{{ __('Send my details') }}"></x-ui.buttons.pill>
                </form>
            @endif
        </section>
    </main>
@endsection
