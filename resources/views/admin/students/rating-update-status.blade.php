<div class="container-fluid pt-3">
    @if(session('rating_update_message'))
        <div class="alert alert-{{ session('rating_update_message.level') }}" role="status">
            {{ session('rating_update_message.text') }}
        </div>
    @endif

    <div class="card">
        <div class="card-header"><h2 class="card-title">Последнее обновление рейтингов ФШР</h2></div>
        <div class="card-body">
            <p class="text-muted">Дата последнего запуска и его результат. Время: <span data-rating-time-zone>UTC</span>.</p>
            <div class="table-responsive">
                <table class="table table-bordered">
                    <thead><tr><th>Рейтинг</th><th>Последний запуск</th><th>Запуск</th><th>Результат</th><th>Обновлено учеников</th><th>Пропущено учеников</th></tr></thead>
                    <tbody>
                    @foreach(\App\Models\RatingUpdateRun::TYPE_LABELS as $type => $label)
                        @php($run = $ratingRuns[$type])
                        <tr>
                            <th>{{ $label }}</th>
                            @if($run)
                                <td><time datetime="{{ $run->started_at->toIso8601String() }}" data-rating-time>{{ $run->started_at->format('d.m.Y H:i') }}</time></td>
                                <td>{{ $run->source === 'manual' ? 'Вручную' : 'Автоматически' }}</td>
                                <td>
                                    {{ $run->statusLabel() }}
                                    @if($run->message)<p class="mb-0 mt-1">{{ $run->message }}</p>@endif
                                </td>
                                <td>{{ $run->status === 'running' ? '—' : $run->results[$type]['updated'] }}</td>
                                <td>
                                    {{ $run->status === 'running' ? '—' : $run->results[$type]['skipped'] }}
                                    @if($run->results[$type]['skipped'] > 0)
                                        <details class="mt-1">
                                            <summary>Причины пропуска</summary>
                                            <ul class="mt-2 pl-3">
                                                @foreach($run->skipped_details as $detail)
                                                    @if($detail['type'] === $type)
                                                        <li>{{ $ratingStudentNames[$detail['student_id']] ?? 'Ученик #'.$detail['student_id'] }}: {{ $detail['reason'] }}</li>
                                                    @endif
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                </td>
                            @else
                                <td colspan="5">Записей о предыдущих запусках пока нет.</td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@push('scripts')
    <script>
      const ratingDateFormatter = new Intl.DateTimeFormat('ru-RU', {dateStyle: 'short', timeStyle: 'short'});
      document.querySelectorAll('[data-rating-time]').forEach(element => {
        const date = new Date(element.dateTime);
        if (!Number.isNaN(date.getTime())) {
          element.textContent = ratingDateFormatter.format(date);
        }
      });
      document.querySelector('[data-rating-time-zone]').textContent = ratingDateFormatter.resolvedOptions().timeZone;
    </script>
@endpush
