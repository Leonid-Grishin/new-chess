<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;

class RequestController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $requests = \App\Models\Request::orderByDesc('created_at')->orderByDesc('id')->paginate(30);
        return view('admin.requests.index', ['requests' => $requests]);
    }

    /**
     * @param int $id
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        \App\Models\Request::findOrFail($id)->delete();
        return redirect()->route('admin.requests')->with('success', 'Заявка успешно удалена');
    }

    public function clear()
    {
        \App\Models\Request::truncate();
        return redirect()->route('admin.requests')->with('success', 'Все записи удалены');
    }
}
