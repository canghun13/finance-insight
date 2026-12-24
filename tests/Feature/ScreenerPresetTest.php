<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScreenerPresetTest extends TestCase
{
    use RefreshDatabase;

    private function conditions(): array
    {
        return ['mode' => 'quarter', 'year' => '2025', 'quarter' => '2', 'basis' => 'cumulative', 'scope' => 'CFS', 'q' => '', 'sort' => 'revenue', 'direction' => 'desc', 'revenue_min' => '123456789012345678901234567890'];
    }

    public function test_authentication_crud_isolation_and_precision(): void
    {
        $this->getJson('/api/screener-presets')->assertUnauthorized();
        $first = User::factory()->create(); $second = User::factory()->create();
        $id = $this->actingAs($first)->postJson('/api/screener-presets', ['name' => ' 성장 ', 'conditions' => $this->conditions()])->assertCreated()->json('id');
        $this->getJson('/api/screener-presets')->assertJsonPath('presets.0.conditions.revenue_min', '123456789012345678901234567890');
        $largeRatio = $this->conditions(); $largeRatio['roe_min'] = str_repeat('9', 129).'.12';
        $this->postJson('/api/screener-presets', ['name' => '정밀도', 'conditions' => $largeRatio])->assertCreated();
        $this->getJson('/api/screener-presets')->assertJsonPath('presets.1.conditions.roe_min', str_repeat('9', 129).'.12');
        $this->postJson('/api/screener-presets', ['name' => '성장', 'conditions' => $this->conditions()])->assertUnprocessable();
        $this->actingAs($second)->getJson('/api/screener-presets')->assertJsonCount(0, 'presets');
        $this->putJson('/api/screener-presets/'.$id, ['name' => '다른 이름', 'conditions' => $this->conditions()])->assertNotFound();
        $this->deleteJson('/api/screener-presets/'.$id)->assertNotFound();
        $this->actingAs($first)->putJson('/api/screener-presets/'.$id, ['name' => '변경', 'conditions' => $this->conditions()])->assertOk();
        $this->deleteJson('/api/screener-presets/'.$id)->assertOk();
    }

    public function test_invalid_conditions_and_limit_are_rejected(): void
    {
        $this->actingAs(User::factory()->create());
        $invalid = $this->conditions(); $invalid['quarter'] = '5';
        $this->postJson('/api/screener-presets', ['name' => '잘못된 조건', 'conditions' => $invalid])->assertUnprocessable();
        $invalid = $this->conditions(); $invalid['revenue_max'] = '1';
        $this->postJson('/api/screener-presets', ['name' => '범위', 'conditions' => $invalid])->assertUnprocessable();
        $invalid = $this->conditions(); $invalid['unexpected'] = '1';
        $this->postJson('/api/screener-presets', ['name' => '필드', 'conditions' => $invalid])->assertUnprocessable();
        for ($i = 0; $i < 20; $i++) $this->postJson('/api/screener-presets', ['name' => '조건'.$i, 'conditions' => $this->conditions()])->assertCreated();
        $this->postJson('/api/screener-presets', ['name' => '초과', 'conditions' => $this->conditions()])->assertUnprocessable();
    }
}
