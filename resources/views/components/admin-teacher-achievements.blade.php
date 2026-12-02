@props(['items'])
@foreach($items as $index => $achievement)
    <div class="achievement-container mt-3 border border-secondary p-2">
        <input class="teacher-achievement-id-input" type="hidden" name="achievement[{{ $index }}][id]" value="{{ $achievement['id'] }}">
        <label class="d-flex">
            <textarea class="form-control teacher-achievement-title-input" name="achievement[{{ $index }}][title]" placeholder="Опишите достижение" style="width: 50%;" maxlength="255" required>{{ $achievement['title'] }}</textarea>
            <span class="d-block ml-3 d-flex flex-wrap align-items-center teacher-achievement-title-label">Достижение</span>
        </label>
        <label class="d-flex mt-2">
            <input style="width: 100px" type="number" class="mr-2 form-control teacher-achievement-order-input" name="achievement[{{ $index }}][order]" value="{{ $achievement['order'] }}" min="-2147483648" max="2147483647">
            <span class="d-block ml-3 d-flex flex-wrap align-items-center teacher-achievement-order-label">Сортировка для Достижения</span>
        </label>
        <div>
            <button type="button" class="button-delete__second-level bg-danger float-right">Удалить достижение</button>
        </div>
        <label class="d-flex mt-2">
            <input style="width: 50px" type="checkbox" class="mr-2 form-control teacher-achievement-is-camp-input" name="achievement[{{ $index }}][is_camp_achievement]" value="1" @checked($achievement['is_camp_achievement'] === '1')>
            <span class="d-block ml-3 d-flex flex-wrap align-items-center">Достижение только на страницу лагеря <span class="text-info ml-3">Галочка - Да</span></span>
        </label>
    </div>
@endforeach
