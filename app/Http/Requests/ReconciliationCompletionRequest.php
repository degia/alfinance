<?php

namespace App\Http\Requests;

use App\Models\Workspace;
use App\Support\Workspace\ActiveWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi penutupan sesi rekonsiliasi.
 *
 * `create_adjustment` adalah persetujuan eksplisit user untuk membuat
 * transaksi penyesuaian sebesar sisa selisih. Nominalnya tidak datang dari
 * form — dihitung ulang server dari transaksi yang tercentang, supaya tidak
 * ada cara menggeser saldo akun lewat angka kiriman client.
 */
class ReconciliationCompletionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $workspaceId = $this->workspaceId();

        return [
            'create_adjustment' => ['nullable', 'boolean'],
            'adjustment_category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('workspace_id', $workspaceId),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'adjustment_category_id.exists' => __('Kategori tidak ditemukan di workspace ini.'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'create_adjustment' => __('buat transaksi penyesuaian'),
            'adjustment_category_id' => __('kategori penyesuaian'),
        ];
    }

    public function createAdjustment(): bool
    {
        return $this->boolean('create_adjustment');
    }

    public function adjustmentCategoryId(): ?int
    {
        return $this->filled('adjustment_category_id')
            ? (int) $this->validated('adjustment_category_id')
            : null;
    }

    private function workspaceId(): int
    {
        $workspace = ActiveWorkspace::workspace();

        abort_if(! $workspace instanceof Workspace, 403);

        return $workspace->id;
    }
}
