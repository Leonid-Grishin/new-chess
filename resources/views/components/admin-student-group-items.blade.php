@props(['items'])
@foreach($items as $index => $item)
    <div class="input-group mb-2">
        <input type="hidden" name="items[{{ $index }}][id]" value="{{ $item['id'] }}">
        <input type="text" class="form-control" name="items[{{ $index }}][text]" value="{{ $item['text'] }}" placeholder="Текст пункта">
        <input type="hidden" name="items[{{ $index }}][sort_order]" value="{{ $item['sort_order'] }}">
        <div class="input-group-append">
            <button type="button" class="btn btn-danger remove-student-group-item">Удалить</button>
        </div>
    </div>
@endforeach
