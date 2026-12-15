@component('mail::message')
# {{ __('emails.property_match.greeting', ['name' => $user->name]) }}

{{ __('emails.property_match.intro') }}

**{{ __('emails.property_match.request_title') }}:** {{ $request->title }}

---

@if($imageUrl)
[![{{ $property->title }}]({{ $imageUrl }})]({{ $propertyUrl }})

@endif
## {{ $summary }}

**{{ $price }}**@if($features) · {{ $features }}@endif


{{ $property->title }}

@if(! empty($reasons))
**{{ __('emails.property_match.match_reasons') }}@if(isset($matchScore)) ({{ $matchScore }}%)@endif:**

@foreach($reasons as $reason)
- {{ $reason }}
@endforeach
@endif

@component('mail::button', ['url' => $propertyUrl])
{{ __('emails.property_match.view_property') }}
@endcomponent

@component('mail::button', ['url' => route('dashboard.requests.show', $request->id), 'color' => 'success'])
{{ __('emails.property_match.view_all_matches') }}
@endcomponent

---

{{ __('emails.property_match.unsubscribe') }}

{{ __('emails.common.regards') }},  
{{ __('emails.common.team') }} {{ config('app.name') }}
@endcomponent
