@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim(config('app.url'), '/') }}/favicon.svg" class="logo" alt="Finance Insight">
</a>
</td>
</tr>
