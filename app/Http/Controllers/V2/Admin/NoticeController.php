<?php

namespace App\Http\Controllers\V2\Admin;

use Illuminate\Database\QueryException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NoticeSave;
use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NoticeController extends Controller
{
    public function fetch(Request $request)
    {
        return $this->success(
            Notice::orderBy('sort', 'ASC')
                ->orderBy('id', 'DESC')
                ->get()
        );
    }

    public function save(NoticeSave $request)
    {
        $data = $request->only([
            'title',
            'content',
            'img_url',
            'tags',
            'show',
            'popup'
        ]);
        $notice = $request->input('id') ? Notice::find($request->input('id')) : new Notice();
        if (!$notice) {
            return $this->fail([400202, '公告不存在']);
        }
        try {
            if (!$notice->fill($data)->save()) {
                return $this->fail([500, '公告保存失败']);
            }
        } catch (QueryException $e) {
            // QueryException includes the announcement body. Log only the database code.
            $code = (int) ($e->errorInfo[1] ?? 0);
            logger()->warning('Notice save failed', ['driver_code' => $code, 'sqlstate' => $e->getCode()]);
            return $this->fail([500, match ($code) {
                1366 => '公告含数据库无法保存的字符，请检查公告字段是否已迁移至 utf8mb4。',
                1406 => '公告字段超过数据库长度限制，请缩短标题、正文或标签。',
                default => '公告保存失败，请检查数据库连接、权限和迁移状态。',
            }]);
        }
        return $this->success(true);
    }



    public function show(Request $request)
    {
        if (empty($request->input('id'))) {
            return $this->fail([500, '公告ID不能为空']);
        }
        $notice = Notice::find($request->input('id'));
        if (!$notice) {
            return $this->fail([400202, '公告不存在']);
        }
        $notice->show = $notice->show ? 0 : 1;
        if (!$notice->save()) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    public function drop(Request $request)
    {
        if (empty($request->input('id'))) {
            return $this->fail([422, '公告ID不能为空']);
        }
        $notice = Notice::find($request->input('id'));
        if (!$notice) {
            return $this->fail([400202, '公告不存在']);
        }
        if (!$notice->delete()) {
            return $this->fail([500, '删除失败']);
        }
        return $this->success(true);
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array'
        ]);

        try {
            DB::beginTransaction();
            foreach ($params['ids'] as $k => $v) {
                $notice = Notice::findOrFail($v);
                $notice->update(['sort' => $k + 1]);
            }
            DB::commit();
            return $this->success(true);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error($e);
            return $this->fail([500, '排序保存失败']);
        }
    }
}
