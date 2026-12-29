@props(['account'])

{{-- An account in the header's switcher: its photo, name, and position or the steps it approves --}}
<flux:avatar size="xs" circle color="auto" :color:seed="$account->email" :src="$account->avatarUrl()" :name="$account->name" :initials="$account->initials()" class="account-avatar" />
{{ $account->name }}{{ ($label = $account->rankLabel() ?? $account->approvesLabel()) ? ' · '.$label : '' }}
