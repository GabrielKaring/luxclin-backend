<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const VOCABULARY_ENDPOINT = '/api/v1/clinical/applied-products';

function makeVocabularyMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

/**
 * Prontuário da clínica com a lista de produtos exatamente como informada.
 *
 * A factory preenche applied_products por padrão, então o campo é sempre
 * passado à mão — do contrário todo prontuário do cenário injeta um produto
 * extra na agregação.
 *
 * @param  array<int, string>|null  $products
 */
function makeRecordWithProducts(Clinic $clinic, ?array $products): ClinicalRecord
{
    return ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'applied_products' => $products,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->admin = makeVocabularyMember($this->clinic->id, 'admin');
});

it('lista os produtos da clínica sem repetição, com a contagem de usos, do mais usado ao menos usado e com desempate alfabético', function (): void {
    makeRecordWithProducts($this->clinic, ['Ácido hialurônico', 'Vitamina C']);
    makeRecordWithProducts($this->clinic, ['Ácido hialurônico']);
    makeRecordWithProducts($this->clinic, ['Ácido hialurônico', 'Toxina botulínica']);
    makeRecordWithProducts($this->clinic, ['Vitamina C']);
    makeRecordWithProducts($this->clinic, ['Enzimas']);

    Passport::actingAs($this->admin);

    $data = $this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data');

    expect($data)->toBe([
        ['name' => 'Ácido hialurônico', 'uses' => 3],
        ['name' => 'Vitamina C', 'uses' => 2],
        ['name' => 'Enzimas', 'uses' => 1],
        ['name' => 'Toxina botulínica', 'uses' => 1],
    ]);

    // O item do vocabulário não carrega nada além do nome e da contagem —
    // nenhum vínculo com paciente, profissional, prontuário ou clínica.
    foreach ($data as $item) {
        expect(array_keys($item))->toBe(['name', 'uses']);
        expect($item['uses'])->toBeInt();
    }
});

it('trata variantes de caixa e de espaços nas pontas como um único produto e devolve a grafia mais usada', function (): void {
    makeRecordWithProducts($this->clinic, ['botox', 'botox']);
    makeRecordWithProducts($this->clinic, ['Botox', 'Botox', 'Botox']);
    makeRecordWithProducts($this->clinic, ['  BOTOX  ']);

    Passport::actingAs($this->admin);

    $data = $this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data');

    expect($data)->toBe([
        ['name' => 'Botox', 'uses' => 6],
    ]);
});

it('não vaza produto registrado em prontuário de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherMember = makeVocabularyMember($otherClinic->id, 'admin');

    makeRecordWithProducts($this->clinic, ['Peeling de diamante', 'Peeling de diamante']);
    makeRecordWithProducts($otherClinic, ['Microagulhamento']);

    Passport::actingAs($this->admin);

    expect($this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data'))->toBe([
        ['name' => 'Peeling de diamante', 'uses' => 2],
    ]);

    Passport::actingAs($otherMember);

    expect($this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data'))->toBe([
        ['name' => 'Microagulhamento', 'uses' => 1],
    ]);
});

it('devolve lista vazia com status 200 quando a clínica não tem produto registrado', function (): void {
    $otherClinic = Clinic::factory()->create();
    makeRecordWithProducts($otherClinic, ['Microagulhamento']);

    makeRecordWithProducts($this->clinic, []);
    makeRecordWithProducts($this->clinic, null);

    Passport::actingAs($this->admin);

    $this->getJson(VOCABULARY_ENDPOINT)
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

it('desconta os produtos do prontuário removido', function (): void {
    makeRecordWithProducts($this->clinic, ['Peeling de diamante']);
    $removed = makeRecordWithProducts($this->clinic, ['Peeling de diamante', 'Microagulhamento']);

    $removed->delete();

    Passport::actingAs($this->admin);

    expect($this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data'))->toBe([
        ['name' => 'Peeling de diamante', 'uses' => 1],
    ]);
});

it('ignora produto gravado como string vazia ou só com espaços', function (): void {
    makeRecordWithProducts($this->clinic, ['', '   ', 'Vitamina C']);
    makeRecordWithProducts($this->clinic, ['', ' ']);

    Passport::actingAs($this->admin);

    expect($this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data'))->toBe([
        ['name' => 'Vitamina C', 'uses' => 1],
    ]);
});

it('ignora produto gravado só com tabulação ou quebra de linha', function (): void {
    makeRecordWithProducts($this->clinic, ["\t", "\n", "\t \n", "\r", 'Vitamina C']);

    Passport::actingAs($this->admin);

    expect($this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data'))->toBe([
        ['name' => 'Vitamina C', 'uses' => 1],
    ]);
});

it('conta como um só produto o nome cercado de tabulação ou quebra de linha', function (): void {
    makeRecordWithProducts($this->clinic, ["\tBotox", "Botox\n", 'Botox']);
    makeRecordWithProducts($this->clinic, ["\r\nBotox \t", ' Vitamina C']);
    makeRecordWithProducts($this->clinic, ["\tVitamina C\n"]);

    Passport::actingAs($this->admin);

    // A grafia devolvida sai sem os invisíveis das pontas, e as variantes
    // somam num único item em vez de ocupar linhas separadas do ranking.
    expect($this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data'))->toBe([
        ['name' => 'Botox', 'uses' => 4],
        ['name' => 'Vitamina C', 'uses' => 2],
    ]);
});

it('limita a lista aos 50 produtos mais usados', function (): void {
    $manyProducts = [];

    for ($i = 1; $i <= 55; $i++) {
        $manyProducts[] = sprintf('Produto %03d', $i);
    }

    makeRecordWithProducts($this->clinic, $manyProducts);
    makeRecordWithProducts($this->clinic, ['Zinco coloidal', 'Zinco coloidal']);

    Passport::actingAs($this->admin);

    $data = $this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data');
    $names = array_column($data, 'name');

    expect($data)->toHaveCount(50);
    // O corte é por frequência, não alfabético: o produto mais usado entra
    // mesmo sendo o último em ordem alfabética.
    expect($data[0])->toBe(['name' => 'Zinco coloidal', 'uses' => 2]);
    expect($names[1])->toBe('Produto 001');
    expect($names[49])->toBe('Produto 049');
    expect($names)->not->toContain('Produto 050');
    expect($names)->not->toContain('Produto 055');
});

it('libera a leitura ao profissional e recusa a quem não tem permissão de ver prontuário', function (): void {
    $professional = makeVocabularyMember($this->clinic->id, 'professional');
    $receptionist = makeVocabularyMember($this->clinic->id, 'receptionist');

    makeRecordWithProducts($this->clinic, ['Vitamina C']);

    Passport::actingAs($professional);

    expect($this->getJson(VOCABULARY_ENDPOINT)->assertOk()->json('data'))->toBe([
        ['name' => 'Vitamina C', 'uses' => 1],
    ]);

    Passport::actingAs($receptionist);

    $this->getJson(VOCABULARY_ENDPOINT)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('recusa a leitura sem autenticação', function (): void {
    makeRecordWithProducts($this->clinic, ['Vitamina C']);

    $this->getJson(VOCABULARY_ENDPOINT)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});
