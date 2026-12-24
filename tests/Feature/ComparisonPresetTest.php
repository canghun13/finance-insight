<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComparisonPresetTest extends TestCase
{
    use RefreshDatabase;

    public function test_crud_isolation_and_validation(): void
    {
        foreach (['00000001', '00000002', '00000003'] as $code) Company::create(['corp_code' => $code, 'corp_name' => $code, 'stock_code' => $code, 'modify_date' => '2025-01-01', 'is_active' => true]);
        $conditions = ['codes' => ['00000002', '00000001'], 'mode' => 'annual', 'scope' => 'CFS', 'year' => '2025', 'basis' => 'quarter', 'metric' => 'revenue'];
        $this->getJson('/api/comparison-presets')->assertUnauthorized();
        $first = User::factory()->create(); $second = User::factory()->create();
        $id = $this->actingAs($first)->postJson('/api/comparison-presets', ['name' => '비교', 'conditions' => $conditions])->assertCreated()->json('id');
        $this->getJson('/api/comparison-presets')->assertJsonPath('presets.0.conditions.codes.0', '00000002');
        $this->postJson('/api/comparison-presets', ['name' => ' 비교 ', 'conditions' => $conditions])->assertUnprocessable();
        $bad = $conditions; $bad['codes'] = ['00000001', '00000001'];
        $this->postJson('/api/comparison-presets', ['name' => '중복', 'conditions' => $bad])->assertUnprocessable();
        $bad['codes'] = ['00000001', '00000002', '00000003', '00000004'];
        $this->postJson('/api/comparison-presets', ['name' => '초과', 'conditions' => $bad])->assertUnprocessable();
        $bad = $conditions; $bad['metric'] = 'invalid';
        $this->postJson('/api/comparison-presets', ['name' => '오류', 'conditions' => $bad])->assertUnprocessable();
        $this->actingAs($second)->getJson('/api/comparison-presets')->assertJsonCount(0, 'presets');
        $this->putJson('/api/comparison-presets/'.$id, ['name' => '다른 사용자', 'conditions' => $conditions])->assertNotFound();
        $this->deleteJson('/api/comparison-presets/'.$id)->assertNotFound();
        $conditions['mode'] = 'quarter';
        $this->actingAs($first)->putJson('/api/comparison-presets/'.$id, ['name' => '분기', 'conditions' => $conditions])->assertOk();
        $this->getJson('/api/comparison-presets')->assertJsonPath('presets.0.conditions.mode', 'quarter');
        $this->deleteJson('/api/comparison-presets/'.$id)->assertOk();
    }
}
