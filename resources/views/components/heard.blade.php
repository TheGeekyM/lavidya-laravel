{{--
    The checkout's optional "How did you hear about us?" field (lavidya/laravel), inside the order form:
        <x-lavidya::heard />
        <x-lavidya::heard class="form-select" label-class="form-label" wrapper-class="mb-3" />
    It posts lavidya_heard; TracksLavidyaRef keeps a valid answer on the new order.
    Attributes (class, required, …) go on the <select>. Labels: lang/vendor/lavidya/{en,ar}/heard.php.
--}}
@props(['id' => 'lavidya_heard', 'label' => null, 'labelClass' => null, 'wrapperClass' => null, 'selected' => null])
@php
    $lavidyaOld = request()->hasSession() ? request()->old('lavidya_heard') : null;
    $lavidyaCurrent = \Lavidya\Laravel\Lavidya::heard($selected ?? $lavidyaOld);
@endphp
<div class="{{ trim('lavidya-heard '.$wrapperClass) }}">
    <label for="{{ $id }}"@if (filled($labelClass)) class="{{ $labelClass }}"@endif>
        {{ $label ?? __('lavidya::heard.label') }}
        <span class="lavidya-heard-optional">({{ __('lavidya::heard.optional') }})</span>
    </label>
    <select id="{{ $id }}" name="lavidya_heard" {{ $attributes }}>
        <option value="">{{ __('lavidya::heard.none') }}</option>
        @foreach (\Lavidya\Laravel\Lavidya::heardOptions() as $lavidyaValue => $lavidyaText)
            <option value="{{ $lavidyaValue }}" @selected($lavidyaCurrent === $lavidyaValue)>{{ $lavidyaText }}</option>
        @endforeach
    </select>
</div>
