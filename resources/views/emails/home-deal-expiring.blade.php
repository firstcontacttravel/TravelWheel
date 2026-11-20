{{-- Internal: a home page deal is about to leave the page. --}}
<x-mail.layout
    :title="'Deal '.$when.': '.$deal->title"
    :preheader="$deal->title.' '.$when.' on the home page'"
    internal
    eyebrow="Internal · Home page deals"
    :heading="$deal->title.' '.$when"
    intro="It leaves the home page's Deals section after its last day. To keep it there, change its end date in the admin. Otherwise, add a new deal so the section doesn't run short."
    :badge="ucfirst($when)"
    :tone="$urgent ? 'danger' : 'warning'"
>
    <x-mail.rows>
        <x-mail.row label="Deal">{{ $deal->title }}</x-mail.row>
        <x-mail.row label="Type">{{ $deal->kind }}</x-mail.row>
        @if ($deal->price !== null)
            <x-mail.row label="Price from">&#8358;{{ number_format((float) $deal->price) }}</x-mail.row>
        @endif
        <x-mail.row label="Last day shown">{{ $lastDay }}</x-mail.row>
        @if ($deal->creator)
            <x-mail.row label="Added by">{{ $deal->creator->name }}</x-mail.row>
        @endif
    </x-mail.rows>

    <x-mail.button :url="$adminUrl">Open the deal</x-mail.button>
</x-mail.layout>
