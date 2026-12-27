@extends('adminLayout::index')

@section('pageContent')
    <x-page-title titleText="{{ __('admin/creator.history_title') }}"></x-page-title>

    <div class="mb-4">
        <x-tabs.tabs>
            @foreach(['applications' => 'applications', 'payouts' => 'payout_accounts', 'appeals' => 'appeals', 'traffic' => 'traffic', 'adjustments' => 'adjustments_history'] as $key => $label)
                <x-tabs.tab-item :active="$section === $key" href="{{ route('admin.creator-monetization.history', ['section' => $key]) }}" textLabel="{{ __('admin/creator.'.$label) }}"></x-tabs.tab-item>
            @endforeach
        </x-tabs.tabs>
    </div>

    <x-content width="w-full">
        @if(session('status'))
            <div class="mb-4 rounded-lg border border-green-700/20 bg-green-700/10 px-4 py-3 text-par-m text-lab-pr" role="status">{{ session('status') }}</div>
        @endif
        @if($errors->any())
            <div class="mb-4 rounded-lg border border-red-600/20 bg-red-600/10 px-4 py-3 text-par-m text-lab-pr" role="alert">{{ $errors->first() }}</div>
        @endif
        <p class="mb-4 text-par-m text-lab-sc">{{ __('admin/creator.history_description') }}</p>
        @if(count($statuses))
            <div class="mb-4">
                <x-tabs.tabs>
                    <x-tabs.tab-item :active="$status === 'all'" href="{{ route('admin.creator-monetization.history', ['section' => $section, 'search' => $search]) }}" textLabel="{{ __('admin/creator.all_statuses') }}"></x-tabs.tab-item>
                    @foreach($statuses as $value)
                        <x-tabs.tab-item :active="$status === $value" href="{{ route('admin.creator-monetization.history', ['section' => $section, 'status' => $value, 'search' => $search]) }}" textLabel="{{ __('admin/creator.statuses.'.$value) }}"></x-tabs.tab-item>
                    @endforeach
                </x-tabs.tabs>
            </div>
        @endif
        <form method="GET" action="{{ route('admin.creator-monetization.history') }}" class="mb-6 flex flex-wrap gap-2">
            <input type="hidden" name="section" value="{{ $section }}">
            <input type="hidden" name="status" value="{{ $status }}">
            <input type="search" name="search" value="{{ $search }}" aria-label="{{ __('admin/creator.search_creators') }}" placeholder="{{ __('admin/creator.search_creators') }}" class="min-h-10 min-w-0 flex-1 rounded-lg border border-bord-pr bg-input-pr px-3 text-par-m text-lab-pr">
            <button type="submit" class="min-h-10 rounded-lg bg-brand-900 px-4 text-par-m text-white">{{ __('admin/creator.search') }}</button>
            @if($search !== '')
                <a href="{{ route('admin.creator-monetization.history', ['section' => $section, 'status' => $status]) }}" class="inline-flex min-h-10 items-center rounded-lg border border-bord-pr px-4 text-par-m text-lab-pr">{{ __('admin/creator.clear') }}</a>
            @endif
        </form>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-par-s text-lab-pr">
                <thead>
                    <tr class="border-b border-bord-pr text-lab-sc">
                        <th class="p-3">#ID</th>
                        <th class="p-3">Creator</th>
                        <th class="p-3">Submitted / created</th>
                        <th class="p-3">Status</th>
                        <th class="p-3">Details</th>
                        <th class="p-3">Review</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($records as $record)
                        @php
                            $creator = in_array($section, ['applications', 'payouts']) ? $record->user : $creators->get($record->creator_id);
                            $recordStatus = $section === 'adjustments' ? null : $record->status;
                            $submitted = match($section) {
                                'applications' => $record->applied_at,
                                'payouts' => $record->submitted_at,
                                default => $record->created_at,
                            };
                        @endphp
                        <tr class="border-b border-bord-pr align-top">
                            <td class="p-3">{{ $record->id }}</td>
                            <td class="p-3">
                                @if($creator)
                                    <a href="{{ $creator->profile_url }}" target="_blank" rel="noopener" class="font-medium hover:underline">{{ $creator->name }}</a>
                                    <p class="mt-1 text-lab-sc">{{ '@'.$creator->username }}</p>
                                @else
                                    Creator #{{ $record->creator_id ?? $record->user_id }}
                                @endif
                            </td>
                            <td class="whitespace-nowrap p-3">{{ $submitted ? \Illuminate\Support\Carbon::parse($submitted)->format('M j, Y g:i A') : '—' }}</td>
                            <td class="p-3">
                                @if($recordStatus)
                                    <span @class(['inline-block rounded-lg border px-3 py-1 font-medium', 'border-green-700/20 bg-green-700/10' => in_array($recordStatus, ['approved', 'verified', 'accepted', 'cleared']), 'border-red-600/20 bg-red-600/10' => in_array($recordStatus, ['rejected', 'suspended', 'confirmed']), 'border-bord-pr bg-fill-qt' => in_array($recordStatus, ['pending', 'open', 'reviewed'])])>{{ __('admin/creator.statuses.'.$recordStatus) }}</span>
                                @else
                                    Posted
                                @endif
                            </td>
                            <td class="min-w-64 max-w-lg break-words p-3">
                                @if($section === 'applications')
                                    <p>{{ __('admin/creator.followers', ['count' => number_format($record->followers_at_application)]) }}</p>
                                    @if($record->approved_at)<p class="mt-1 text-lab-sc">Approved: {{ $record->approved_at->format('M j, Y g:i A') }}</p>@endif
                                    <p class="mt-1 whitespace-pre-wrap">{{ $record->review_reason }}</p>
                                @elseif($section === 'payouts')
                                    <p>{{ __('admin/creator.payout_method', ['method' => $record->payment_method]) }}</p>
                                    <p class="mt-1 whitespace-pre-wrap">{{ $record->details }}</p>
                                    <p class="mt-1 whitespace-pre-wrap text-lab-sc">{{ $record->review_reason }}</p>
                                @elseif($section === 'appeals')
                                    <p class="whitespace-pre-wrap">{{ $record->reason }}</p>
                                    @if($record->evidence)<p class="mt-1 whitespace-pre-wrap text-lab-sc">{{ $record->evidence }}</p>@endif
                                    <p class="mt-1 whitespace-pre-wrap text-lab-sc">{{ $record->admin_note }}</p>
                                @elseif($section === 'traffic')
                                    <p>{{ $record->reason_code }} · {{ $record->event_count }} events · Viewer #{{ $record->viewer_id ?? '—' }}</p>
                                    <p class="mt-1 whitespace-pre-wrap text-lab-sc">{{ $record->reviewer_note }}</p>
                                @else
                                    <p class="font-medium">{{ $record->amount_cents > 0 ? '+' : '' }}{{ number_format($record->amount_cents / 100, 2) }} {{ $record->currency }}</p>
                                    <p class="mt-1 whitespace-pre-wrap">{{ $record->reason }}</p>
                                    <p class="mt-1 text-lab-sc">Admin #{{ $record->created_by }} · {{ $record->idempotency_key }}</p>
                                @endif
                                @if(in_array($section, ['payouts', 'appeals', 'traffic']) && $record->reviewed_at)
                                    <p class="mt-2 text-lab-sc">Reviewed: {{ \Illuminate\Support\Carbon::parse($record->reviewed_at)->format('M j, Y g:i A') }} · Admin #{{ $record->reviewed_by }}</p>
                                @endif
                            </td>
                            <td class="p-3">
                                @if($section === 'applications' || ($section === 'payouts' && $recordStatus === 'pending') || ($section === 'appeals' && $recordStatus === 'pending') || $section === 'traffic')
                                    @php
                                        $reviewRoute = match($section) {
                                            'applications' => 'admin.creator-monetization.review',
                                            'payouts' => 'admin.creator-monetization.payout-accounts.review',
                                            'appeals' => 'admin.creator-monetization.appeals.review',
                                            'traffic' => 'admin.creator-monetization.traffic.review',
                                        };
                                        $reviewOptions = match($section) {
                                            'applications' => ['approved', 'rejected', 'suspended'],
                                            'payouts' => ['verified', 'rejected'],
                                            'appeals' => ['accepted', 'rejected'],
                                            'traffic' => ['reviewed', 'confirmed', 'cleared'],
                                        };
                                        $noteField = match($section) { 'appeals' => 'admin_note', 'traffic' => 'reviewer_note', default => 'review_reason' };
                                    @endphp
                                    <form method="POST" action="{{ route($reviewRoute, $record->id) }}" class="flex min-w-64 flex-col gap-2">
                                        @csrf
                                        <textarea name="{{ $noteField }}" rows="2" maxlength="{{ $section === 'appeals' ? 4000 : 2000 }}" @required($section === 'appeals') placeholder="{{ __('admin/creator.review_note') }}" aria-label="{{ __('admin/creator.review_note') }}" class="rounded-lg border border-bord-pr bg-input-pr px-3 py-2 text-lab-pr">{{ $record->{$noteField} }}</textarea>
                                        <select name="status" required aria-label="{{ __('admin/creator.application_status') }}" class="min-h-10 rounded-lg border border-bord-pr bg-input-pr px-3 text-lab-pr">
                                            <option value="" @selected(!in_array($recordStatus, $reviewOptions)) disabled>Select decision</option>
                                            @foreach($reviewOptions as $option)
                                                <option value="{{ $option }}" @selected($recordStatus === $option)>{{ __('admin/creator.statuses.'.$option) }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="min-h-10 rounded-lg border border-bord-pr bg-fill-qt px-3 text-lab-pr">{{ __('admin/creator.save') }}</button>
                                    </form>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-5 text-lab-sc">{{ __('admin/creator.no_records') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $records->onEachSide(1)->links('pagination.index') }}</div>
    </x-content>
@endsection
