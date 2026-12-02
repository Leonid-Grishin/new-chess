@props(['items'])
@foreach($items as $index => $item)
    <div class="price-item border rounded p-3 mb-3">
        <div class="form-row align-items-end">
            <div class="col-md-9">
                <label>Текст пункта</label>
                <input type="text" name="items[{{ $index }}][title]" class="form-control"
                       value="{{ $item['title'] }}" maxlength="255" placeholder="Например: Обратная связь от тренера" required>
            </div>
            <div class="col-md-2">
                <label>Порядок</label>
                <input type="number" name="items[{{ $index }}][sort_order]" class="form-control"
                       value="{{ $item['sort_order'] }}" min="0" max="4294967295">
            </div>
            <div class="col-md-1">
                <button type="button" class="btn btn-danger remove-price-item">
                    <i class="fas fa-trash"></i>
                </button>
            </div>
        </div>
    </div>
@endforeach
