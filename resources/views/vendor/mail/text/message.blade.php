{{-- Laravel's layout with the store's name (CMS site name) and the storefront address instead of APP_NAME / APP_URL. --}}
@php($storeName = \App\Support\StoreContact::get()['name'])
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="\App\Support\StoreContact::frontendUrl() ?? config('app.url')">
            {{ $storeName }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            © {{ date('Y') }} {{ $storeName }}. @lang('All rights reserved.')
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
