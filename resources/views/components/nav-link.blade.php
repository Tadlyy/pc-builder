@props(['href' => '#'])

@php
    $path = ltrim((string) parse_url($href, PHP_URL_PATH), '/');
    $active = request()->path() === $path || ($path !== '' && str_starts_with(request()->path(), $path));
    $classes = $active
        ? 'relative px-2 py-2 font-semibold text-[#3d6643] after:absolute after:inset-x-2 after:bottom-0 after:h-0.5 after:bg-[#547a59] dark:text-[#a8d0ad] dark:after:bg-[#9fc3a2] transition-colors duration-200'
        : 'px-2 py-2 font-medium text-[#62665f] hover:text-[#20231f] dark:text-[#b2b7ad] dark:hover:text-white transition-colors duration-200';
@endphp

<a href="{{ $href }}" {{ $attributes }} class="{{ $classes }}">{{ $slot }}</a>
