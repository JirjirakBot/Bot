<section class="ep" id="ep-{{ strtolower($verb) }}-{{ trim(preg_replace('/[^a-z0-9]+/i', '-', $path), '-') }}">
    <div class="sig">
        <span class="verb {{ $verb }}">{{ $verb }}</span>
        <code>{{ $path }}</code>
    </div>
    <h3>{{ $title }}</h3>
    <p>{{ $desc }}</p>

    @if ($params !== [])
        <table>
            <tr><th>پارامتر</th><th>کجا</th><th>نوع</th><th>توضیح</th></tr>
            @foreach ($params as [$pn, $pw, $pt, $pd])
                <tr><td><code>{{ $pn }}</code></td><td>{{ $pw }}</td><td>{{ $pt }}</td><td>{{ $pd }}</td></tr>
            @endforeach
        </table>
    @endif

    <pre>curl -X {{ $verb }} \
  -H "{{ $auth }}" \
  -H "Accept: application/json"@if ($verb === 'POST') \
  -H "Content-Type: application/json" \
  -d '{ ... }'@endif \
  "{{ $base }}{{ $path }}"</pre>

    <details open>
        <summary>نمونهٔ پاسخ</summary>
        <pre>{{ $sample }}</pre>
    </details>

    @if ($errors !== [])
        <table>
            <tr><th>وضعیت</th><th>error</th><th>معنی</th></tr>
            @foreach ($errors as [$es, $ec, $em])
                <tr><td>{{ $es }}</td><td><code>{{ $ec }}</code></td><td>{{ $em }}</td></tr>
            @endforeach
        </table>
    @endif
</section>
