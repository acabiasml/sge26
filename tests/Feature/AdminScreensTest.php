<?php

namespace Tests\Feature;

use App\Models\AcademicCourse;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\DiaryAssessment;
use App\Models\HistoryCurriculumComponent;
use App\Models\IssuedDocument;
use App\Models\KnowledgeArea;
use App\Models\OfficialDocument;
use App\Models\Person;
use App\Models\PersonContact;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\StudentAcademicHistory;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\CredentialRegistry;
use App\Support\OfficialDocumentPdf;
use App\Support\PdfLetterhead;
use App\Support\StudentHistoryEditGuard;
use App\Support\UnifiedStudentHistorySynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminScreensTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_open_main_admin_screens(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('schools.index'))->assertOk();
        $this->actingAs($admin)->get(route('schools.create'))->assertOk();
        $this->actingAs($admin)->get(route('people.index'))->assertOk();
        $this->actingAs($admin)->get(route('people.create'))->assertOk();
        $this->actingAs($admin)->get(route('people.create'))->assertSee('Bélgica - Belga');
        $this->actingAs($admin)->get(route('data-quality.index'))->assertOk();
        $this->actingAs($admin)->get(route('official-documents.create'))
            ->assertOk()->assertSee('id="confirmActionModal"', false)
            ->assertSee('id="imageDescriptionModal"', false)
            ->assertSee('data-no-loading="true"', false);
        $this->actingAs($admin)->get(route('announcements.index'))->assertOk();
        $this->actingAs($admin)->get(route('audit-logs.index'))->assertOk();
    }

    public function test_person_gender_uses_a_selector_and_accepts_only_canonical_choices(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $person = Person::query()->create(['full_name' => 'Pessoa de Teste']);
        $response = $this->actingAs($admin)->get(route('people.edit', $person))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(['Masculino', 'Feminino'], array_map(fn (\DOMAttr $option) => $option->value,
            iterator_to_array($xpath->query('//select[@name="school_gender"]/option[@value!=""]/@value'))));
        $this->assertSame(0, $xpath->query('//input[@name="school_gender"]')->length);

        $form = ['full_name' => $person->full_name, 'school_gender' => 'Feminino'];
        $this->put(route('people.update', $person), $form)->assertSessionHasNoErrors();
        $this->assertSame('Feminino', $person->fresh()->school_gender);
        $this->put(route('people.update', $person), array_replace($form, ['school_gender' => 'fem']))
            ->assertSessionHasErrors('school_gender');
        $this->assertSame('Feminino', $person->fresh()->school_gender);
    }

    public function test_manager_sees_only_managed_schools_and_cannot_manage_global_registry(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $otherSchool = School::query()->create($this->officialSchoolData(['name' => 'Escola B']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);

        $this->actingAs($manager)->get(route('schools.index'))->assertOk()
            ->assertSee('Escola A')
            ->assertDontSee('Escola B')
            ->assertSee(route('schools.edit', $school), false);
        $this->get(route('schools.create'))->assertForbidden();
        $this->post(route('schools.store'), $this->officialSchoolData())->assertForbidden();
        $this->delete(route('schools.destroy', $school))->assertForbidden();
        $this->get(route('schools.edit', $school))->assertOk()->assertDontSee('name="active"', false);
        $this->get(route('schools.edit', $otherSchool))->assertForbidden();
        $this->put(route('schools.update', $otherSchool), ['phone' => '(66) 3000-0001'])->assertForbidden();

        $this->put(route('schools.update', $school), array_replace($school->getAttributes(), [
            'phone' => '(66) 3000-0001',
            'active' => false,
            'registry_medium' => 'physical',
            'document_authorizations' => $school->document_authorizations,
        ]))->assertSessionHasNoErrors()->assertRedirect(route('schools.edit', $school));
        $this->assertSame('(66) 3000-0001', $school->fresh()->phone);
        $this->assertTrue($school->fresh()->active);
        $this->assertTrue($school->fresh()->usesPhysicalRegistry());
        $this->assertNotSame('(66) 3000-0001', $otherSchool->fresh()->phone);

        $this->actingAs($manager)->get(route('schools.academic-years.index', $school))->assertOk()
            ->assertSee(route('schools.edit', $school), false);
        $this->actingAs($manager)->get(route('schools.academic-years.index', $otherSchool))->assertForbidden();
        $this->actingAs($manager)->get(route('people.index'))->assertOk();
        $this->actingAs($manager)->get(route('people.create'))->assertOk();
        $this->actingAs($manager)->get(route('official-documents.create'))->assertOk();
    }

    public function test_manager_can_emit_official_document_for_managed_school(): void
    {
        Storage::fake('local');
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'documentos@ctjj.org');

        $this->actingAs($manager)
            ->post(route('official-documents.store'), [
                'school_id' => $school->id,
                'type' => OfficialDocument::TYPE_LETTER,
                'visibility' => OfficialDocument::VISIBILITY_PUBLIC,
                'title' => 'Ofício de teste',
                'orientation' => 'portrait',
                'line_spacing' => '1.15',
                'content_html' => '<p style="text-align: center; color: red;">Conteúdo oficial <script>alert(1)</script><span style="font-family: &quot;DejaVu Serif&quot;; font-size: 14pt;">válido</span>.</p>',
            ])
            ->assertOk()
            ->assertHeader('content-disposition');

        $document = OfficialDocument::query()->with('issuedDocument')->firstOrFail();

        $this->assertSame($school->id, $document->school_id);
        $this->assertSame(OfficialDocument::VISIBILITY_PUBLIC, $document->visibility);
        $this->assertSame(1.15, (float) $document->line_spacing);
        $this->assertStringNotContainsString('script', $document->content_html);
        $this->assertStringContainsString('text-align: center', $document->content_html);
        $this->assertStringContainsString('font-family: DejaVu Serif', $document->content_html);
        $this->assertStringContainsString('font-size: 14pt', $document->content_html);
        $this->assertStringNotContainsString('color: red', $document->content_html);
        $this->assertDatabaseHas('issued_documents', [
            'id' => $document->issued_document_id,
            'type' => 'official-document',
            'school_id' => $school->id,
        ]);
        $this->assertInstanceOf(IssuedDocument::class, $document->issuedDocument);
        $originalBytes = Storage::disk('local')->get($document->issuedDocument->file_path);
        $code = $document->issuedDocument->verification_code;
        $school->update(['name' => 'Nome alterado depois da emissão']);
        $this->travel(1)->days();
        $this->actingAs($manager)->get(route('official-documents.reissue', $document))
            ->assertOk()->assertContent($originalBytes);
        $this->assertDatabaseCount('official_documents', 1);
        $this->assertDatabaseCount('issued_documents', 1);
        $this->assertSame($code, $document->issuedDocument->fresh()->verification_code);
        Storage::disk('local')->delete($document->issuedDocument->file_path);
        $this->actingAs($manager)->get(route('official-documents.reissue', $document))->assertNotFound();

    }

    public function test_management_can_use_maintainer_letterhead_for_its_managed_schools(): void
    {
        Storage::fake('local');
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola da Secretaria']));
        $otherSchool = School::query()->create($this->officialSchoolData(['name' => 'Escola fora da Gestão']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $manager->person->schoolRoles()->sole()->update(['position' => PersonSchoolRole::POSITION_COORDINATOR]);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        $url = route('official-documents.create');
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('Apenas Centro Técnico');
        $this->actingAs($manager)->get($url)->assertOk()
            ->assertSee('Cabeçalho da escola')->assertSee('Apenas Centro Técnico')->assertDontSee($otherSchool->name);

        $letterhead = null;
        View::composer('official-documents.pdf', function ($view) use (&$letterhead): void {
            $letterhead = $view->getData()['letterhead'];
        });
        $data = [
            'school_id' => $school->id, 'title' => 'Ofício em papel da mantenedora',
            'orientation' => 'portrait', 'line_spacing' => '1.5', 'content_html' => '<p>Ofício de teste</p>',
            'visibility' => OfficialDocument::VISIBILITY_PUBLIC,
            'letterhead_scope' => OfficialDocument::LETTERHEAD_MAINTAINER,
        ];
        $this->postJson(route('official-documents.store'), array_replace($data, ['school_id' => $otherSchool->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('school_id');
        $this->assertDatabaseCount('official_documents', 0);

        $issuedPdf = $this->post(route('official-documents.store'), $data)
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $document = OfficialDocument::query()->sole();
        $this->assertSame($school->id, $document->school_id);
        $this->assertSame(OfficialDocument::LETTERHEAD_MAINTAINER, $document->letterheadScope());
        $this->assertSame(PdfLetterhead::make()['lines'], $letterhead['lines']);
        $this->assertNull($letterhead['school_logo']);
        $this->assertSame(PdfLetterhead::make($school)['footer_lines'], $letterhead['footer_lines']);
        $this->get(route('official-documents.edit', $document))
            ->assertOk()->assertSee('value="maintainer" selected', false);
        $this->get(route('official-documents.reissue', $document))
            ->assertOk()->assertContent($issuedPdf->getContent());
    }

    public function test_official_document_retains_table_and_image_when_reedited_and_reissued(): void
    {
        Storage::fake('local');
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola Imagens']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'imagens@ctjj.org');
        $image = imagecreatetruecolor(40, 20);
        ob_start();
        imagepng($image);
        $src = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $html = '<table><tbody><tr><td colspan="2">Tabela de teste</td></tr><tr><td>Imagem</td><td><img src="'.$src.'" alt="Exemplo" style="width: 50%"></td></tr></tbody></table>';
        $this->actingAs($manager)->post(route('official-documents.store'), [
            'school_id' => $school->id, 'title' => 'Documento com imagem', 'orientation' => 'portrait', 'line_spacing' => '1.5', 'content_html' => $html,
            'visibility' => OfficialDocument::VISIBILITY_PUBLIC,
        ])->assertOk()->assertHeader('content-type', 'application/pdf');
        $document = OfficialDocument::query()->with('issuedDocument')->firstOrFail();
        $this->assertStringContainsString($src, $document->content_html);
        $this->assertStringContainsString('colspan="2"', $document->content_html);
        $this->get(route('official-documents.edit', $document))->assertOk()->assertSee($src, false)->assertSee('summernote-bs4.min.js', false);
        $bytes = Storage::disk('local')->get($document->issuedDocument->file_path);
        $this->get(route('official-documents.reissue', $document))->assertOk()->assertContent($bytes);
    }

    public function test_long_official_document_keeps_three_footer_lines_clear_of_body_and_pagination_on_every_page(): void
    {
        $document = new OfficialDocument(['title' => str_repeat('Título extenso do documento ', 7), 'orientation' => 'portrait', 'line_spacing' => 1.5,
            'content_html' => str_repeat('<p>CONTEUDO Texto para verificar a separação entre o cabeçalho e o corpo do documento.</p>', 90)]);
        $issued = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'BEABA-TEST-ABCD-1234']);
        $issued->setRelation('issuedBy', null);
        foreach (['portrait', 'landscape'] as $orientation) {
            $document->orientation = $orientation;
            $pdf = app(OfficialDocumentPdf::class)->make([
                'officialDocument' => $document, 'issuedDocument' => $issued,
                'verificationUrl' => 'https://ctjj.org/sge/documentos/verificar/PREVIA',
                'letterhead' => [
                    'lines' => ['Centro Técnico Juvenil de Jarudore', 'Certificação institucional', 'Escola de teste', 'CNPJ e endereço', 'Credenciamento e autorização'],
                    'footer_lines' => [
                        'Tel.: (66) 99999-9999 | E-mail: secretaria@escola.example | Site: https://escola.example',
                        'Endereço: '.str_repeat('Rua de teste com endereço extenso ', 4).'CEP 78000-000',
                    ],
                ],
            ]);
            $headers = [];
            $bodies = [];
            $bottoms = [];
            $footers = [];
            $lines = [];
            $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$headers, &$bodies, &$bottoms, &$footers, &$lines): void {
                $node = $frame->get_node();
                $box = $frame->get_border_box();
                $page = $canvas->get_page_number();
                if ($node instanceof \DOMElement && $node->tagName === 'header') {
                    $headers[$page] = $box['y'] + $box['h'];
                }
                if ($node->nodeType === XML_TEXT_NODE && str_starts_with($node->nodeValue, 'CONTEUDO')) {
                    $bottoms[$page] = max($bottoms[$page] ?? 0, $box['y'] + $box['h']);
                    $bodies[$page] = min($bodies[$page] ?? PHP_FLOAT_MAX, $box['y']);
                }
                if ($node instanceof \DOMElement && $node->tagName === 'footer') {
                    $footers[$page] = $box['y'];
                }
                if ($node->nodeType === XML_TEXT_NODE && $node->parentNode instanceof \DOMElement
                    && str_starts_with($node->parentNode->getAttribute('class'), 'document-footer-')
                    && trim($node->nodeValue) !== '') {
                    $lines[$page][] = $box['y'];
                    $this->assertGreaterThan(80, $box['x']);
                    $this->assertLessThan($canvas->get_width() - 85, $box['x'] + $box['w']);
                }
            }]]);
            $this->assertStringStartsWith('%PDF-', $pdf->output());
            $this->assertGreaterThan(1, count($bodies));
            foreach ($bodies as $page => $top) {
                $this->assertArrayHasKey($page, $headers);
                $this->assertCount(3, array_unique($lines[$page]));
                $this->assertGreaterThan($bottoms[$page] + 5, $footers[$page]);
                $this->assertGreaterThan($headers[$page] + 5, $top, 'Conteúdo sobreposto ao cabeçalho na página '.$page);
            }
        }
    }

    public function test_official_document_can_append_one_numbered_page_with_letterhead_and_no_body(): void
    {
        Storage::fake('local');
        $school = School::query()->create($this->officialSchoolData());
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'editor@escola.example');
        $this->actingAs($manager)->get(route('official-documents.create'))
            ->assertOk()->assertSee('Incluir página em branco no final')->assertSee('aria-pressed="false"', false);
        $data = [
            'school_id' => $school->id, 'title' => 'Ata de teste', 'visibility' => 'private',
            'orientation' => 'portrait', 'line_spacing' => 1.5, 'content_html' => '<p>Texto da ata</p>',
        ];
        $this->post(route('official-documents.store'), $data + ['append_blank_page' => 2])
            ->assertSessionHasErrors('append_blank_page');
        foreach ([true, false] as $append) {
            $response = $this->post(route('official-documents.store'), $data + ['append_blank_page' => (int) $append])->assertOk();
            $document = OfficialDocument::query()->latest('id')->firstOrFail();
            $this->assertSame($append, $document->issuedDocument->payload['append_blank_page']);
            $this->assertSame($append ? 2 : 1, preg_match_all('~/Type\s*/Page\b~', $response->getContent()));
            $this->get(route('official-documents.edit', $document))
                ->assertSee('id="append_blank_page" value="'.(int) $append.'"', false);
            $this->get(route('official-documents.reissue', $document))->assertContent($response->getContent());

            $pdf = app(OfficialDocumentPdf::class)->forDocument($document);
            $tags = [];
            $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => static function ($frame, $canvas) use (&$tags): void {
                $node = $frame->get_node();
                if ($node instanceof \DOMElement) {
                    $tags[$canvas->get_page_number()][] = $node->tagName;
                }
            }]]);
            $pdf->render();
            $this->assertContains('main', $tags[1]);
            if ($append) {
                $this->assertContains('header', $tags[2]);
                $this->assertContains('footer', $tags[2]);
                $this->assertNotContains('main', $tags[2]);
            } else {
                $this->assertArrayNotHasKey(2, $tags);
            }
        }
    }

    public function test_saved_document_can_be_reedited_without_changing_original(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'reedicao@ctjj.org');
        $original = OfficialDocument::query()->create([
            'school_id' => $school->id, 'created_by_user_id' => $manager->id,
            'type' => OfficialDocument::TYPE_LETTER, 'title' => 'Ofício anterior',
            'content_html' => '<p align="center">Texto original</p>',
            'paper_size' => 'a4', 'orientation' => 'landscape', 'line_spacing' => 1.15,
        ]);
        $this->actingAs($manager)->get(route('official-documents.edit', $original))
            ->assertOk()->assertSee('Texto original')->assertSee('text-align: center', false)
            ->assertSee('novo código de autenticidade');
        $this->actingAs($manager)->post(route('official-documents.store'), [
            'school_id' => $school->id, 'type' => $original->type, 'title' => 'Ofício reemitido',
            'visibility' => OfficialDocument::VISIBILITY_PUBLIC,
            'orientation' => $original->orientation, 'line_spacing' => $original->line_spacing,
            'content_html' => '<p align="right" onclick="alert(1)">Texto revisado</p><ul><li style="text-align: center">Item centralizado</li></ul>',
        ])->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame('<p align="center">Texto original</p>', $original->fresh()->content_html);
        $new = OfficialDocument::query()->latest('id')->firstOrFail();
        $this->assertNotSame($original->id, $new->id);
        $this->assertNotNull($new->issued_document_id);
        $this->assertStringContainsString('text-align: right', $new->content_html);
        $this->assertStringContainsString('<li style="text-align: center">', $new->content_html);
        $this->assertStringNotContainsString('onclick', $new->content_html);
    }

    public function test_manager_cannot_reedit_document_from_another_school(): void
    {
        $school = School::query()->create(['name' => 'Escola A']);
        $other = School::query()->create(['name' => 'Escola B']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'escopo-documento@ctjj.org');
        $document = OfficialDocument::query()->create([
            'school_id' => $other->id, 'created_by_user_id' => $manager->id, 'title' => 'Restrito', 'content_html' => '<p>Restrito</p>',
            'type' => OfficialDocument::TYPE_OTHER, 'orientation' => 'portrait', 'line_spacing' => 1.5,
        ]);
        $this->actingAs($manager)->get(route('official-documents.edit', $document))->assertForbidden();
        $this->actingAs($manager)->get(route('official-documents.reissue', $document))->assertForbidden();
        $this->actingAs($manager)->get(route('official-documents.create'))->assertDontSee('Restrito');
    }

    public function test_legacy_reissue_keeps_original_code_date_and_content(): void
    {
        Storage::fake('local');
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'legado@ctjj.org');
        $issued = IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'verification_code' => 'BEABA-LEGADO',
            'type' => 'official-document', 'school_id' => $school->id, 'issued_by_user_id' => $manager->id, 'person_id' => $manager->person_id,
            'issued_at' => '2026-02-01 12:00:00',
        ]);
        $document = OfficialDocument::query()->create([
            'school_id' => $school->id, 'created_by_user_id' => $manager->id, 'issued_document_id' => $issued->id,
            'title' => 'Documento antigo', 'content_html' => '<p>Conteúdo original</p>',
            'type' => OfficialDocument::TYPE_OTHER, 'orientation' => 'portrait', 'line_spacing' => 1.5,
        ]);
        $this->actingAs($manager)->get(route('official-documents.create'))
            ->assertOk()->assertSeeInOrder(['BEABA-LEGADO', 'Emitido em:', '01/02/2026 08:00', 'Emitido por:', $manager->person->full_name]);
        $issued->update(['issued_by_user_id' => null]);
        $this->get(route('official-documents.create'))
            ->assertSeeInOrder(['BEABA-LEGADO', 'Emitido por:', $manager->person->full_name]);
        $issued->update(['issued_by_user_id' => $manager->id]);
        $manager->update(['locale' => 'it']);
        $response = $this->actingAs($manager)->get(route('official-documents.reissue', $document));
        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame('pt_BR', app()->getLocale());
        $this->assertSame('BEABA-LEGADO', $issued->fresh()->verification_code);
        $this->assertSame('2026-02-01 12:00:00', $issued->fresh()->issued_at->format('Y-m-d H:i:s'));
        $this->assertSame('<p>Conteúdo original</p>', $document->fresh()->content_html);
        $this->assertDatabaseCount('issued_documents', 1);
        $this->assertDatabaseCount('official_documents', 1);
        $this->actingAs($manager)->get(route('official-documents.reissue', $document))
            ->assertContent($response->getContent());
    }

    public function test_official_document_list_has_pagination_and_pdf_uses_new_tab(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'paginas@ctjj.org');
        foreach (range(1, 6) as $number) {
            OfficialDocument::query()->create([
                'school_id' => $school->id, 'created_by_user_id' => $manager->id,
                'title' => 'Documento Número '.$number, 'content_html' => '<p>Teste</p>',
                'type' => OfficialDocument::TYPE_OTHER, 'orientation' => 'portrait', 'line_spacing' => 1.5,
            ]);
        }
        $this->actingAs($manager)->get(route('official-documents.create'))
            ->assertOk()->assertSee('Documento Número 6')->assertDontSee('Documento Número 1')
            ->assertSee('nextPage', false)->assertSee('target="_blank"', false);
        $this->actingAs($manager)->get(route('official-documents.create', ['page' => 2]))
            ->assertOk()->assertSee('Documento Número 1')->assertDontSee('Documento Número 6');
    }

    public function test_official_documents_are_separated_by_school_and_author(): void
    {
        $school = School::query()->create(['name' => 'Escola A']);
        $otherSchool = School::query()->create(['name' => 'Escola B']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $school->id);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        $makeDocument = fn (string $title, int $schoolId, int $authorId, string $visibility) => OfficialDocument::query()->create([
            'school_id' => $schoolId, 'created_by_user_id' => $authorId,
            'private_owner_user_id' => $visibility === OfficialDocument::VISIBILITY_PRIVATE ? $authorId : null,
            'title' => $title, 'content_html' => '<p>Texto</p>',
            'type' => OfficialDocument::TYPE_OTHER, 'orientation' => 'portrait', 'line_spacing' => 1.5,
            'visibility' => $visibility,
        ]);

        $public = $makeDocument('Publico Escola A', $school->id, $manager->id, OfficialDocument::VISIBILITY_PUBLIC);
        $otherPublic = $makeDocument('Publico Escola B', $otherSchool->id, $manager->id, OfficialDocument::VISIBILITY_PUBLIC);
        $private = $makeDocument('Privado Gestor', $school->id, $manager->id, OfficialDocument::VISIBILITY_PRIVATE);
        $ownPrivate = $makeDocument('Privado Professor', $school->id, $teacher->id, OfficialDocument::VISIBILITY_PRIVATE);
        $ownPublic = $makeDocument('Publico Professor', $school->id, $teacher->id, OfficialDocument::VISIBILITY_PUBLIC);

        $this->actingAs($teacher)->get(route('official-documents.create'))
            ->assertOk()->assertSee('Publico Escola A')->assertDontSee('Publico Escola B')
            ->assertDontSee('Privado Gestor')->assertDontSee('Novo documento em papel timbrado')
            ->assertSee('Públicos')->assertSee('Meus')
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('visibility=all', false);
        $this->actingAs($teacher)->get(route('official-documents.create', ['visibility' => 'mine']))
            ->assertOk()->assertSee('Privado Professor')->assertSee('Publico Professor')
            ->assertDontSee('Privado Gestor')->assertDontSee('Publico Escola A');
        $this->actingAs($teacher)->get(route('official-documents.create', ['visibility' => 'all']))->assertForbidden();
        $this->actingAs($teacher)->get(route('official-documents.create', ['visibility' => 'private']))
            ->assertOk()->assertSee('Privado Professor');
        $this->actingAs($teacher)->get(route('official-documents.reissue', $private))->assertForbidden();
        $this->actingAs($teacher)->get(route('official-documents.edit', $private))->assertForbidden();
        $this->actingAs($teacher)->get(route('official-documents.reissue', $otherPublic))->assertForbidden();
        $this->actingAs($teacher)->get(route('official-documents.reissue', $public))->assertNotFound();
        $this->actingAs($teacher)->get(route('official-documents.reissue', $ownPrivate))->assertNotFound();
        $this->actingAs($manager)->get(route('official-documents.create', ['visibility' => 'mine']))
            ->assertSee('Privado Gestor')->assertSee('Publico Escola A')
            ->assertDontSee('Privado Professor')->assertDontSee('Publico Escola B');
        $this->actingAs($admin)->get(route('official-documents.create', ['visibility' => 'mine']))
            ->assertOk()->assertSee('Todos')->assertDontSee('Privado Gestor');
        $this->actingAs($admin)->get(route('official-documents.create', ['visibility' => 'all']))
            ->assertSee('Privado Gestor')->assertSee('Privado Professor')
            ->assertSee('Publico Escola B')->assertSee($ownPublic->title)
            ->assertSee('aria-label="Excluir '.$ownPublic->title.'"', false);

        $this->actingAs($manager)->patch(route('official-documents.visibility', $private), ['visibility' => 'public'])
            ->assertForbidden();
        $this->actingAs($admin)->patch(route('official-documents.visibility', $private), ['visibility' => 'public'])
            ->assertRedirect(route('official-documents.create', ['visibility' => 'public']));
        $this->assertSame(OfficialDocument::VISIBILITY_PUBLIC, $private->fresh()->visibility);
        $this->assertNull($private->fresh()->private_owner_user_id);
        $this->actingAs($teacher)->get(route('official-documents.create'))->assertSee('Privado Gestor');
        $this->actingAs($admin)->patch(route('official-documents.visibility', $private), [
            'visibility' => 'private', 'private_owner_user_id' => $manager->id,
        ])
            ->assertRedirect(route('official-documents.create', ['visibility' => 'all']));
        $response = $this->actingAs($admin)->get(route('official-documents.create', ['visibility' => 'all']));
        $this->assertSame(1, substr_count($response->getContent(), 'Visibilidade do documento atualizada.'));
        $this->actingAs($teacher)->get(route('official-documents.create'))->assertDontSee('Privado Gestor');
        $this->actingAs($teacher)->post(route('official-documents.store'), [
            'school_id' => $school->id, 'title' => 'Emissão indevida',
            'visibility' => OfficialDocument::VISIBILITY_PRIVATE,
            'orientation' => 'portrait', 'line_spacing' => '1.5', 'content_html' => '<p>Texto</p>',
        ])->assertForbidden();
    }

    public function test_admin_must_choose_owner_when_making_public_document_private(): void
    {
        $school = School::query()->create(['name' => 'Escola A']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $school->id);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $document = OfficialDocument::query()->create([
            'school_id' => $school->id, 'created_by_user_id' => $manager->id,
            'title' => 'Documento para professor', 'content_html' => '<p>Texto</p>',
            'type' => OfficialDocument::TYPE_OTHER, 'orientation' => 'portrait', 'line_spacing' => 1.5,
            'visibility' => OfficialDocument::VISIBILITY_PUBLIC,
        ]);

        $this->actingAs($manager)->get(route('official-documents.private-owner', $document))->assertForbidden();
        $this->actingAs($admin)->get(route('official-documents.create'))
            ->assertSee(route('official-documents.private-owner', $document));
        $this->actingAs($admin)->get(route('official-documents.private-owner', $document))
            ->assertOk()->assertSee('Proprietário do documento')
            ->assertSee($teacher->email)->assertSee($manager->email);

        $this->actingAs($admin)->patch(route('official-documents.visibility', $document), [
            'visibility' => OfficialDocument::VISIBILITY_PRIVATE,
        ])->assertSessionHasErrors('private_owner_user_id');
        $this->actingAs($admin)->patch(route('official-documents.visibility', $document), [
            'visibility' => OfficialDocument::VISIBILITY_PRIVATE,
            'private_owner_user_id' => 999999,
        ])->assertSessionHasErrors('private_owner_user_id');
        $this->assertSame(OfficialDocument::VISIBILITY_PUBLIC, $document->fresh()->visibility);

        $this->actingAs($admin)->patch(route('official-documents.visibility', $document), [
            'visibility' => OfficialDocument::VISIBILITY_PRIVATE,
            'private_owner_user_id' => $teacher->id,
        ])->assertRedirect(route('official-documents.create', ['visibility' => 'all']));

        $document->refresh();
        $this->assertSame($manager->id, $document->created_by_user_id);
        $this->assertSame($teacher->id, $document->private_owner_user_id);
        $this->actingAs($manager)->get(route('official-documents.create', ['visibility' => 'mine']))
            ->assertDontSee($document->title);
        $this->actingAs($manager)->get(route('official-documents.reissue', $document))->assertForbidden();
        $this->actingAs($manager)->delete(route('official-documents.destroy', $document))->assertForbidden();
        $this->actingAs($teacher)->get(route('official-documents.create', ['visibility' => 'mine']))
            ->assertSee($document->title)
            ->assertSee('action="'.route('official-documents.destroy', $document).'"', false);
        $this->actingAs($teacher)->get(route('official-documents.reissue', $document))->assertNotFound();
        $this->actingAs($teacher)->delete(route('official-documents.destroy', $document))
            ->assertRedirect(route('official-documents.create', ['visibility' => 'mine']));
        $this->assertDatabaseMissing('official_documents', ['id' => $document->id]);
    }

    public function test_official_document_visibility_must_be_chosen_when_issued(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);

        $this->actingAs($manager)->post(route('official-documents.store'), [
            'school_id' => $school->id, 'title' => 'Sem visibilidade',
            'orientation' => 'portrait', 'line_spacing' => '1.5', 'content_html' => '<p>Texto</p>',
        ])->assertSessionHasErrors('visibility');
        $this->assertDatabaseCount('official_documents', 0);
    }

    public function test_private_document_is_saved_with_its_chosen_visibility(): void
    {
        Storage::fake('local');
        $school = School::query()->create($this->officialSchoolData());
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);

        $this->actingAs($manager)->post(route('official-documents.store'), [
            'school_id' => $school->id, 'title' => 'Documento reservado',
            'visibility' => OfficialDocument::VISIBILITY_PRIVATE,
            'orientation' => 'portrait', 'line_spacing' => '1.5', 'content_html' => '<p>Texto</p>',
        ])->assertOk()->assertHeader('content-type', 'application/pdf');

        $document = OfficialDocument::query()->firstOrFail();
        $this->assertSame(OfficialDocument::VISIBILITY_PRIVATE, $document->visibility);
        $this->assertSame($manager->id, $document->private_owner_user_id);
        $this->actingAs($manager)->get(route('official-documents.create'))
            ->assertDontSee('Documento Reservado');
        $this->actingAs($manager)->get(route('official-documents.create', ['visibility' => 'mine']))
            ->assertSee('Documento Reservado');
    }

    public function test_new_and_reedited_official_documents_default_to_private(): void
    {
        $school = School::query()->create(['name' => 'Escola A']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $public = OfficialDocument::query()->create([
            'school_id' => $school->id, 'created_by_user_id' => $manager->id,
            'title' => 'Documento anterior', 'content_html' => '<p>Texto</p>',
            'type' => OfficialDocument::TYPE_OTHER, 'orientation' => 'portrait', 'line_spacing' => 1.5,
            'visibility' => OfficialDocument::VISIBILITY_PUBLIC,
        ]);

        $this->actingAs($manager)->get(route('official-documents.create'))
            ->assertOk()->assertSee('value="private" selected', false);
        $this->actingAs($manager)->get(route('official-documents.edit', $public))
            ->assertOk()->assertSee('value="private" selected', false);
    }

    public function test_only_author_can_delete_private_document_and_only_admin_can_delete_public_document(): void
    {
        Storage::fake('local');
        $school = School::query()->create(['name' => 'Escola A']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $school->id);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        $makeDocument = fn (string $title, int $authorId, string $visibility) => OfficialDocument::query()->create([
            'school_id' => $school->id, 'created_by_user_id' => $authorId,
            'private_owner_user_id' => $visibility === OfficialDocument::VISIBILITY_PRIVATE ? $authorId : null,
            'title' => $title, 'content_html' => '<p>Texto</p>',
            'type' => OfficialDocument::TYPE_OTHER, 'orientation' => 'portrait', 'line_spacing' => 1.5,
            'visibility' => $visibility,
        ]);

        $private = $makeDocument('Documento privado gestor', $manager->id, OfficialDocument::VISIBILITY_PRIVATE);
        $teacherPrivate = $makeDocument('Documento privado professor', $teacher->id, OfficialDocument::VISIBILITY_PRIVATE);
        $public = $makeDocument('Documento publico gestor', $manager->id, OfficialDocument::VISIBILITY_PUBLIC);
        $issued = IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'verification_code' => 'BEABA-EXCLUIR',
            'type' => 'official-document', 'person_id' => $manager->person_id,
            'school_id' => $school->id, 'issued_by_user_id' => $manager->id,
            'file_path' => 'issued-documents/teste-exclusao.pdf', 'issued_at' => now(),
        ]);
        $private->update(['issued_document_id' => $issued->id]);
        Storage::disk('local')->put($issued->file_path, '%PDF-teste');

        $this->actingAs($manager)->get(route('official-documents.create', ['visibility' => 'mine']))
            ->assertSee('action="'.route('official-documents.destroy', $private).'"', false)
            ->assertDontSee('action="'.route('official-documents.destroy', $teacherPrivate).'"', false);
        $this->actingAs($manager)->get(route('official-documents.create'))
            ->assertDontSee('action="'.route('official-documents.destroy', $public).'"', false);
        $this->actingAs($manager)->delete(route('official-documents.destroy', $teacherPrivate))->assertForbidden();
        $this->actingAs($manager)->delete(route('official-documents.destroy', $public))->assertForbidden();
        $this->actingAs($teacher)->delete(route('official-documents.destroy', $private))->assertForbidden();

        $this->actingAs($manager)->delete(route('official-documents.destroy', $private))
            ->assertRedirect(route('official-documents.create', ['visibility' => 'mine']));
        $this->assertDatabaseMissing('official_documents', ['id' => $private->id]);
        $this->assertDatabaseMissing('issued_documents', ['id' => $issued->id]);
        Storage::disk('local')->assertMissing($issued->file_path);
        $this->get(route('documents.verify', $issued->verification_code))->assertNotFound();

        $this->actingAs($teacher)->delete(route('official-documents.destroy', $teacherPrivate))
            ->assertRedirect(route('official-documents.create', ['visibility' => 'mine']));
        $this->actingAs($admin)->get(route('official-documents.create'))
            ->assertSee('action="'.route('official-documents.destroy', $public).'"', false);
        $this->actingAs($admin)->delete(route('official-documents.destroy', $public))
            ->assertRedirect(route('official-documents.create', ['visibility' => 'public']));
        $this->assertDatabaseCount('official_documents', 0);
    }

    public function test_manager_cannot_emit_official_document_for_other_school(): void
    {
        $managedSchool = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $otherSchool = School::query()->create(['name' => 'Escola B', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $managedSchool->id, 'documentos.outro@ctjj.org');

        $this->actingAs($manager)
            ->post(route('official-documents.store'), [
                'school_id' => $otherSchool->id,
                'type' => OfficialDocument::TYPE_NOTICE,
                'visibility' => OfficialDocument::VISIBILITY_PUBLIC,
                'title' => 'Comunicado indevido',
                'orientation' => 'portrait',
                'line_spacing' => '1.5',
                'content_html' => '<p>Texto</p>',
            ])
            ->assertSessionHasErrors('school_id');

        $this->assertDatabaseMissing('official_documents', [
            'school_id' => $otherSchool->id,
        ]);
    }

    public function test_school_state_must_be_a_valid_brazilian_state(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        $this->actingAs($admin)
            ->post(route('schools.store'), [
                'name' => 'Escola Teste',
                'cnpj' => '12.345.678/0001-90',
                'state' => 'XX',
                'active' => '1',
            ])
            ->assertSessionHasErrors('state');

        $this->assertDatabaseMissing('schools', [
            'name' => 'Escola Teste',
        ]);
    }

    public function test_administrator_can_save_school_institutional_data(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        $this->actingAs($admin)
            ->post(route('schools.store'), [
                'name' => 'Escola Institucional',
                'legal_name' => 'Centro Tecnico Juvenil de Jarudore',
                'cnpj' => '00.176.974/0001-20',
                'inep' => '51061716',
                'founded_at' => '1990-01-15',
                'phone' => '(66) 99613-6796',
                'address' => 'Rua de Teste',
                'city' => 'Poxoreu',
                'state' => 'MT',
                'postal_code' => '78700-000',
                'email' => 'ctjj.mt@gmail.com',
                'website' => 'https://ctjj.org',
                'letterhead_text' => 'Texto para papel timbrado.',
                'address' => 'Av. Sao Joao',
                'city' => 'Poxoreu',
                'state' => 'MT',
                'postal_code' => '78700-970',
                'active' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('schools', [
            'name' => 'Escola Institucional',
            'founded_at' => '1990-01-15 00:00:00',
            'website' => 'https://ctjj.org',
            'letterhead_text' => 'Texto para papel timbrado.',
        ]);
    }

    public function test_administrator_can_upload_school_logo_and_path_is_saved(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create([
            'name' => 'Liceu Pedagógico São Francisco de Assis',
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->put(route('schools.update', $school), [
                'name' => $school->name,
                'legal_name' => 'Centro Tecnico Juvenil de Jarudore',
                'cnpj' => '00.176.974/0001-20',
                'inep' => '51061716',
                'founded_at' => '1990-10-04',
                'phone' => '(66) 99613-6796',
                'address' => 'Rua de Teste',
                'city' => 'Poxoreu',
                'state' => 'MT',
                'postal_code' => '78700-000',
                'email' => 'ctjj.mt@gmail.com',
                'website' => 'https://ctjj.org',
                'letterhead_text' => 'Credenciamento e autorizacao vigentes.',
                'address' => 'Av. Sao Joao',
                'district' => 'Jarudore',
                'number' => 's/n',
                'city' => 'Poxoreu',
                'state' => 'MT',
                'postal_code' => '78700-970',
                'active' => '1',
                'logo' => UploadedFile::fake()->image('logo-liceu.jpg', 120, 80),
            ])
            ->assertRedirect(route('schools.edit', $school));

        $school->refresh();

        $this->assertNotNull($school->logo_path);
        $this->assertStringStartsWith('brand/schools/', $school->logo_path);
        $this->assertTrue(File::exists(public_path($school->logo_path)));

        File::delete(public_path($school->logo_path));
    }

    public function test_administrator_can_delete_school_without_roles(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Sem Vínculos']);

        $this->actingAs($admin)
            ->delete(route('schools.destroy', $school))
            ->assertRedirect(route('schools.index'));

        $this->assertDatabaseMissing('schools', [
            'id' => $school->id,
        ]);
    }

    public function test_school_with_roles_cannot_be_deleted(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Com Vínculo']);
        $person = Person::query()->create([
            'full_name' => 'Pessoa Vinculada',
            'institutional_email' => 'vinculada@ctjj.org',
        ]);
        $person->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->delete(route('schools.destroy', $school))
            ->assertRedirect(route('schools.index'));

        $this->assertDatabaseHas('schools', [
            'id' => $school->id,
        ]);
    }

    public function test_administrator_can_delete_person_without_roles(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $person = Person::query()->create([
            'full_name' => 'Pessoa Sem Vinculo',
            'institutional_email' => 'pessoa.sem.vinculo@ctjj.org',
        ]);

        $this->actingAs($admin)
            ->delete(route('people.destroy', $person))
            ->assertRedirect(route('people.index'));

        $this->assertDatabaseMissing('people', [
            'id' => $person->id,
        ]);
    }

    public function test_person_with_role_cannot_be_deleted(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Pessoa Vinculada']);
        $person = Person::query()->create([
            'full_name' => 'Pessoa Com Vinculo',
            'institutional_email' => 'pessoa.com.vinculo@ctjj.org',
        ]);
        $person->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->delete(route('people.destroy', $person))
            ->assertRedirect(route('people.show', $person));

        $this->assertDatabaseHas('people', [
            'id' => $person->id,
        ]);
    }

    public function test_administrator_can_update_person_role_period(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola do Vinculo']);
        $person = Person::query()->create([
            'full_name' => 'Pessoa Com Periodo',
            'institutional_email' => 'pessoa.periodo@ctjj.org',
            'cpf' => '12345678901',
            'active' => true,
        ]);
        $role = $person->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
            'started_at' => '2026-01-20',
            'ended_at' => null,
        ]);

        $this->actingAs($admin)
            ->put(route('people.roles.update', [$person, $role]), [
                'school_id' => $school->id,
                'role' => PersonSchoolRole::ROLE_STUDENT,
                'active' => '1',
                'started_at' => '2026-02-03',
                'ended_at' => '2026-12-18',
            ])
            ->assertRedirect(route('people.show', $person));

        $this->assertDatabaseHas('person_school_roles', [
            'id' => $role->id,
            'started_at' => '2026-02-03 00:00:00',
            'ended_at' => '2026-12-18 00:00:00',
        ]);
    }

    public function test_administrator_can_update_administration_role_start_date(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $role = $admin->person->schoolRoles()->firstOrFail();

        $this->actingAs($admin)
            ->put(route('people.roles.update', [$admin->person, $role]), [
                'school_id' => null,
                'role' => PersonSchoolRole::ROLE_ADMINISTRATOR,
                'active' => '1',
                'started_at' => '2026-01-01',
                'ended_at' => null,
            ])
            ->assertRedirect(route('people.show', $admin->person));

        $this->assertDatabaseHas('person_school_roles', [
            'id' => $role->id,
            'started_at' => '2026-01-01 00:00:00',
            'ended_at' => null,
        ]);
    }

    public function test_administrator_can_add_person_contact_without_creating_related_person(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = Person::query()->create([
            'full_name' => 'Estudante',
            'institutional_email' => 'aluno@ctjj.org',
        ]);

        $this->actingAs($admin)
            ->post(route('people.contacts.store', $student), [
                'name' => 'Responsavel Sem Acesso',
                'relationship_type' => PersonContact::TYPE_LEGAL_GUARDIAN,
                'cpf' => '123.456.789-10',
                'nis' => '12345678901',
                'phone' => '(65) 99999-0000',
                'address' => 'Rua de Teste',
                'city' => 'Poxoreu',
                'state' => 'MT',
                'postal_code' => '78700-000',
                'legal_guardian' => '1',
                'emergency_contact' => '1',
            ])
            ->assertRedirect(route('people.show', $student));

        $this->assertDatabaseHas('person_contacts', [
            'person_id' => $student->id,
            'name' => 'Responsavel Sem Acesso',
            'relationship_type' => PersonContact::TYPE_LEGAL_GUARDIAN,
            'nis' => '12345678901',
            'legal_guardian' => true,
            'emergency_contact' => true,
        ]);

        $this->assertDatabaseMissing('people', [
            'full_name' => 'Responsavel Sem Acesso',
        ]);
    }

    public function test_administrator_can_delete_contact_from_person_without_roles(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $person = Person::query()->create([
            'full_name' => 'Pessoa Sem Vinculo',
            'institutional_email' => 'sem.vinculo@ctjj.org',
        ]);
        $contact = $person->contacts()->create([
            'name' => 'Contato Removivel',
            'relationship_type' => PersonContact::TYPE_LEGAL_GUARDIAN,
        ]);

        $this->actingAs($admin)
            ->delete(route('people.contacts.destroy', [$person, $contact]))
            ->assertRedirect(route('people.show', $person));

        $this->assertDatabaseMissing('person_contacts', [
            'id' => $contact->id,
        ]);
    }

    public function test_people_filter_combines_role_and_school_on_the_same_active_role(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $liceu = School::query()->create(['name' => 'Liceu Pedagógico São Francisco de Assis', 'active' => true]);
        $laura = School::query()->create(['name' => 'Escola Laura Vicuña', 'active' => true]);

        $teacherAtLiceu = Person::query()->create([
            'full_name' => 'Docente do Liceu',
            'institutional_email' => 'docente.liceu@ctjj.org',
            'cpf' => '11122233344',
            'active' => true,
        ]);
        $teacherAtLiceu->schoolRoles()->create([
            'school_id' => $liceu->id,
            'role' => PersonSchoolRole::ROLE_TEACHER,
            'active' => true,
            'started_at' => now()->subMonth()->toDateString(),
        ]);

        $studentAtLiceuTeacherElsewhere = Person::query()->create([
            'full_name' => 'Estudante do Liceu Docente Fora',
            'institutional_email' => 'docente.fora@ctjj.org',
            'cpf' => '55566677788',
            'active' => true,
        ]);
        $studentAtLiceuTeacherElsewhere->schoolRoles()->create([
            'school_id' => $liceu->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
            'started_at' => now()->subYear()->toDateString(),
        ]);
        $studentAtLiceuTeacherElsewhere->schoolRoles()->create([
            'school_id' => $laura->id,
            'role' => PersonSchoolRole::ROLE_TEACHER,
            'active' => true,
            'started_at' => now()->subMonth()->toDateString(),
        ]);

        $this->actingAs($admin)
            ->get(route('people.index', [
                'table-filters' => [
                    'situacao' => '1',
                    'papel' => PersonSchoolRole::ROLE_TEACHER,
                    'escola' => (string) $liceu->id,
                ],
            ]))
            ->assertOk()
            ->assertSee('Docente do Liceu')
            ->assertDontSee('Estudante do Liceu Docente Fora');
    }

    public function test_people_filter_can_select_inactive_or_ended_school_roles(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola dos Vínculos', 'active' => true]);

        $activeTeacher = Person::query()->create([
            'full_name' => 'Docente Com Vínculo Atual',
            'institutional_email' => 'docente.atual@ctjj.org',
            'cpf' => '11122233344',
            'active' => true,
        ]);
        $activeTeacher->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_TEACHER,
            'active' => true,
            'started_at' => now()->subMonth()->toDateString(),
        ]);

        $endedTeacher = Person::query()->create([
            'full_name' => 'Docente Com Vínculo Encerrado',
            'institutional_email' => 'docente.encerrado@ctjj.org',
            'cpf' => '55566677788',
            'active' => true,
        ]);
        $endedTeacher->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_TEACHER,
            'active' => true,
            'started_at' => now()->subYear()->toDateString(),
            'ended_at' => now()->subDay()->toDateString(),
        ]);

        $this->actingAs($admin)
            ->get(route('people.index', [
                'table-filters' => [
                    'papel' => PersonSchoolRole::ROLE_TEACHER,
                    'escola' => (string) $school->id,
                    'vinculo' => 'inativos',
                ],
            ]))
            ->assertOk()
            ->assertSee('Docente Com Vínculo Encerrado')
            ->assertDontSee('Docente Com Vínculo Atual');
    }

    public function test_inactive_incomplete_people_do_not_appear_as_registration_pendencies(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola de Teste']);

        Person::query()->create([
            'full_name' => 'Pessoa Inativa Incompleta',
            'active' => false,
        ]);

        $activePerson = Person::query()->create([
            'full_name' => 'Pessoa Ativa Incompleta',
            'active' => false,
        ]);
        $activePerson->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('data-quality.index'))
            ->assertOk()
            ->assertSee('Pessoa Ativa Incompleta')
            ->assertDontSee('Pessoa Inativa Incompleta');
    }

    public function test_inactive_people_roles_and_contacts_do_not_appear_as_registration_pendencies(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola de Teste']);

        $inactivePerson = Person::query()->create([
            'full_name' => 'Pessoa Inativa Com Vínculo Pendente',
            'active' => false,
        ]);
        $inactivePerson->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => false,
            'started_at' => null,
        ]);
        $inactivePerson->contacts()->create([
            'name' => 'Responsável de Inativo Sem Contato',
            'relationship_type' => PersonContact::TYPE_LEGAL_GUARDIAN,
            'legal_guardian' => true,
        ]);

        $activePerson = Person::query()->create([
            'full_name' => 'Pessoa Ativa Com Vínculo Pendente',
            'active' => true,
        ]);
        $activePerson->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
            'started_at' => null,
        ]);
        $activePerson->contacts()->create([
            'name' => 'Responsável de Ativo Sem Contato',
            'relationship_type' => PersonContact::TYPE_LEGAL_GUARDIAN,
            'legal_guardian' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('data-quality.index'))
            ->assertOk()
            ->assertSee('Pessoa Ativa Com Vínculo Pendente')
            ->assertSee('Responsável de Ativo Sem Contato')
            ->assertDontSee('Pessoa Inativa Com Vínculo Pendente')
            ->assertDontSee('Responsável de Inativo Sem Contato');
    }

    public function test_administrator_can_filter_registration_pendencies_by_school(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $liceu = School::query()->create(['name' => 'Liceu Pedagógico São Francisco de Assis']);
        $laura = School::query()->create(['name' => 'Escola Laura Vicuña']);

        $personAtLiceu = Person::query()->create([
            'full_name' => 'Pessoa Pendente Liceu',
            'active' => true,
        ]);
        $personAtLiceu->schoolRoles()->create([
            'school_id' => $liceu->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $personAtLaura = Person::query()->create([
            'full_name' => 'Pessoa Pendente Laura',
            'active' => true,
        ]);
        $personAtLaura->schoolRoles()->create([
            'school_id' => $laura->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('data-quality.index', ['school_id' => $liceu->id]))
            ->assertOk()
            ->assertSee('Pessoa Pendente Liceu')
            ->assertDontSee('Pessoa Pendente Laura');
    }

    public function test_conformity_center_filters_by_severity_and_exports_pdf(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Conferência']);

        $person = Person::query()->create([
            'full_name' => 'Pessoa Sem CPF',
            'active' => true,
        ]);
        $person->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('data-quality.index', ['school_id' => $school->id, 'severity' => 'danger']))
            ->assertOk()
            ->assertSee('Conformidade documental e acadêmica')
            ->assertDontSee('Central única de conformidade')
            ->assertSee('Pessoa Sem CPF')
            ->assertSee('PDF da conferência');

        $this->actingAs($admin)
            ->get(route('data-quality.pdf', ['school_id' => $school->id, 'severity' => 'danger']))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertDatabaseHas('issued_documents', [
            'type' => 'data-quality-compliance-report',
            'person_id' => $admin->person_id,
            'school_id' => $school->id,
        ]);
    }

    public function test_conformity_accepts_student_without_cpf_when_parent_has_cpf(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Conferência']);
        $student = Person::query()->create([
            'full_name' => 'Estudante Sem CPF Próprio',
            'birth_date' => now()->subYears(12),
            'birth_city' => 'Rondonópolis',
            'birth_state' => 'MT',
            'nationality' => 'Brasileira',
            'mother_name' => 'Mãe Identificada',
            'address' => 'Rua Um',
            'city' => 'Rondonópolis',
            'state' => 'MT',
            'postal_code' => '78700000',
        ]);
        $student->schoolRoles()->create([
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);
        $student->contacts()->create([
            'name' => 'Mãe Identificada',
            'relationship_type' => PersonContact::TYPE_MOTHER,
            'cpf' => '12345678901',
            'legal_guardian' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('data-quality.index', ['school_id' => $school->id, 'severity' => 'danger']))
            ->assertOk()
            ->assertDontSee('Estudantes sem CPF próprio e sem CPF na filiação')
            ->assertDontSee('Profissionais ativos sem CPF');
    }

    public function test_conformity_flags_current_class_without_matrix_and_period_without_assessment(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Acadêmica']);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $period = AcademicPeriod::withoutEvents(fn () => AcademicPeriod::query()->create([
            'academic_year_id' => $year->id,
            'name' => 'I Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]));
        SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'starts_period_id' => $period->id,
            'ends_period_id' => $period->id,
            'name' => '6º Ano A',
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('data-quality.index', ['school_id' => $school->id, 'severity' => 'danger']))
            ->assertOk()
            ->assertSee('Turmas ativas sem matriz vinculada')
            ->assertSee('Períodos sem avaliação configurada')
            ->assertSee('6º Ano A')
            ->assertSee('I Bimestre');
    }

    public function test_manager_only_sees_registration_pendencies_from_managed_school(): void
    {
        $liceu = School::query()->create(['name' => 'Liceu Pedagógico São Francisco de Assis']);
        $laura = School::query()->create(['name' => 'Escola Laura Vicuña']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $liceu->id);

        $personAtLiceu = Person::query()->create([
            'full_name' => 'Pessoa Visível Gestão',
            'active' => true,
        ]);
        $personAtLiceu->schoolRoles()->create([
            'school_id' => $liceu->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $personAtLaura = Person::query()->create([
            'full_name' => 'Pessoa Oculta Gestão',
            'active' => true,
        ]);
        $personAtLaura->schoolRoles()->create([
            'school_id' => $laura->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);

        $profile = $this->actingAs($manager)->get(route('profile.edit'))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$profile->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " nav-item ")]/a[@href="'.route('data-quality.index').'"]')->length);

        $this->get(route('data-quality.index', ['school_id' => $laura->id]))
            ->assertOk()
            ->assertSee('Pessoa Visível Gestão')
            ->assertDontSee('Pessoa Oculta Gestão');

        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $liceu->id);
        $this->actingAs($teacher)->get(route('profile.edit'))
            ->assertOk()->assertDontSee('href="'.route('data-quality.index').'"', false);
        $this->get(route('data-quality.index'))->assertForbidden();
        $this->get(route('data-quality.pdf'))->assertForbidden();
    }

    public function test_dashboard_shows_active_month_calendars_grouped_by_school_for_administrator(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $liceu = School::query()->create(['name' => 'Liceu Pedagógico São Francisco de Assis', 'active' => true]);
        $laura = School::query()->create(['name' => 'Escola Laura Vicuña', 'active' => true]);

        $liceuYear = $this->activeAcademicYear($liceu, 'Educação Básica 2026');
        $lauraYear = $this->activeAcademicYear($laura, 'Ensino Médio 2026');

        $this->calendarDay($liceuYear, 'Aula regular');
        $this->calendarDay($lauraYear, 'Conselho de Classe')->update([
            'type' => CalendarDay::TYPE_CLASS_COUNCIL,
            'counts_as_school_day' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Calendário escolar')
            ->assertSee('Educação Básica 2026')
            ->assertSee('Liceu Pedagógico São Francisco de Assis')
            ->assertSee('Aula regular')
            ->assertSee('Ensino Médio 2026')
            ->assertSee('Escola Laura Vicuña')
            ->assertSee('Conselho de Classe');

        $this->get(route('dashboard.indicators'))->assertOk()
            ->assertSee('background-color: var(--sge-chart-letivo)', false)
            ->assertDontSee('background-color: var(--sge-chart-conselho-classe)', false);
    }

    public function test_full_calendar_can_navigate_months_and_does_not_double_count_the_same_school_date(): void
    {
        $this->travelTo(Carbon::parse('2026-11-11 12:00:00', 'America/Cuiaba'));
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $firstSchool = School::query()->create(['name' => 'Escola Um', 'active' => true]);
        $secondSchool = School::query()->create(['name' => 'Escola Dois', 'active' => true]);
        $firstYear = $this->activeAcademicYear($firstSchool, 'Calendário Um');
        $secondYear = $this->activeAcademicYear($secondSchool, 'Calendário Dois');
        $selectedMonth = now()->copy()->subMonth()->startOfMonth();

        foreach ([$firstYear, $secondYear] as $year) {
            CalendarDay::query()->create([
                'academic_year_id' => $year->id,
                'date' => $selectedMonth->toDateString(),
                'type' => CalendarDay::TYPE_SCHOOL_DAY,
                'counts_as_school_day' => true,
                'title' => 'Dia compartilhado',
            ]);
        }

        $this->actingAs($admin)
            ->get(route('dashboard.calendar', ['calendar_month' => $selectedMonth->format('Y-m')]))
            ->assertOk()
            ->assertSee(ucfirst($selectedMonth->translatedFormat('F/Y')))
            ->assertSee('1 dia letivo')
            ->assertSee('Dia compartilhado');
    }

    public function test_dashboard_calendar_navigation_is_consistent_on_initial_load_reload_and_month_links(): void
    {
        $this->travelTo(Carbon::parse('2026-11-11 12:00:00', 'America/Sao_Paulo'));
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Calendário', 'active' => true]);
        AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Calendário 2026',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-18',
            'active' => true,
        ]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->actingAs($admin)->get(route('dashboard.calendar'))
                ->assertOk()
                ->assertViewHas('calendarMonth', fn ($month) => $month->format('Y-m') === '2026-11')
                ->assertViewHas('calendarPreviousMonth', fn ($month) => $month?->format('Y-m') === '2026-10')
                ->assertViewHas('calendarNextMonth', fn ($month) => $month?->format('Y-m') === '2026-12')
                ->assertSee(route('dashboard.calendar', ['calendar_month' => '2026-12']).'#calendar-heading', false);
            $this->assertMatchesRegularExpression('/datetime="2026-11-11"\s+aria-current="date"/', $response->getContent());
        }

        $this->get(route('dashboard.calendar', ['calendar_month' => '2026-12']))
            ->assertOk()
            ->assertViewHas('calendarMonth', fn ($month) => $month->format('Y-m') === '2026-12')
            ->assertViewHas('calendarPreviousMonth', fn ($month) => $month?->format('Y-m') === '2026-11')
            ->assertViewHas('calendarNextMonth', null);
        $this->get(route('dashboard.calendar', ['calendar_month' => '2026-01']))
            ->assertOk()
            ->assertViewHas('calendarPreviousMonth', null)
            ->assertViewHas('calendarNextMonth', fn ($month) => $month?->format('Y-m') === '2026-02');
    }

    public function test_dashboard_calendar_without_academic_years_has_no_adjacent_month_links(): void
    {
        $this->travelTo(Carbon::parse('2026-11-11 12:00:00', 'America/Sao_Paulo'));
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        foreach ([[], ['calendar_month' => '2026-11']] as $query) {
            $this->actingAs($admin)->get(route('dashboard.calendar', $query))
                ->assertOk()
                ->assertViewHas('calendarMonth', fn ($month) => $month->format('Y-m') === '2026-11')
                ->assertViewHas('calendarPreviousMonth', null)
                ->assertViewHas('calendarNextMonth', null);
        }
    }

    public function test_dashboard_month_days_chart_uses_the_same_unique_dates_and_school_day_rule_as_calendar(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $firstSchool = School::query()->create(['name' => 'Escola Um', 'active' => true]);
        $secondSchool = School::query()->create(['name' => 'Escola Dois', 'active' => true]);
        $firstYear = $this->activeAcademicYear($firstSchool, 'Calendário Um');
        $secondYear = $this->activeAcademicYear($secondSchool, 'Calendário Dois');
        $month = now()->copy()->startOfMonth();

        $firstYear->periods()->create([
            'name' => 'Bimestre do mês',
            'starts_at' => $month->toDateString(),
            'ends_at' => $month->copy()->endOfMonth()->toDateString(),
            'position' => 1,
        ]);

        CalendarDay::query()->create([
            'academic_year_id' => $firstYear->id,
            'date' => $month->toDateString(),
            'type' => CalendarDay::TYPE_CLASS_COUNCIL,
            'counts_as_school_day' => true,
        ]);
        CalendarDay::query()->create([
            'academic_year_id' => $secondYear->id,
            'date' => $month->toDateString(),
            'type' => CalendarDay::TYPE_RECESS,
            'counts_as_school_day' => false,
        ]);
        CalendarDay::query()->create([
            'academic_year_id' => $secondYear->id,
            'date' => $month->copy()->addDay()->toDateString(),
            'type' => CalendarDay::TYPE_HOLIDAY,
            'counts_as_school_day' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('dashboard.calendar', ['calendar_month' => $month->format('Y-m')]))
            ->assertOk()
            ->assertSee('is-in-period sge-calendar-period-1', false)
            ->assertSee('data-calendar-mark="IP">IP*</span>', false)
            ->assertSee('data-calendar-mark="CC">CC</span>', false)
            ->assertSee('data-calendar-mark="RE">RE</span>', false)
            ->assertDontSee('data-calendar-mark="FF"', false)
            ->assertViewHas('calendarGrid', fn (array $grid): bool => $grid['school_days_count'] === 1);

        $this->get(route('dashboard.indicators', ['calendar_month' => $month->format('Y-m')]))
            ->assertOk()
            ->assertViewHas('calendarTypeChart', function (array $chart): bool {
                $counts = array_combine($chart['types'], $chart['values']);

                return count($counts) === 2
                    && ($counts[CalendarDay::TYPE_SCHOOL_DAY] ?? null) === 1
                    && ($counts[CalendarDay::TYPE_HOLIDAY] ?? null) === 1;
            });
    }

    public function test_imported_external_history_loads_and_preserves_transcribed_data_on_edit(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id, 'historico-importado@ctjj.org')->person;
        $history = StudentAcademicHistory::query()->create([
            'person_id' => $student->id, 'school_id' => $school->id,
            'created_by_person_id' => $admin->person_id, 'updated_by_person_id' => $admin->person_id,
            'title' => 'Histórico importado', 'stage' => 'Ensino Fundamental', 'education_stage' => 'fundamental',
            'is_unified' => true, 'legal_basis' => 'Documento de origem', 'issued_place' => 'Poxoréu-MT', 'issued_date' => '2026-01-01', 'active' => true,
        ]);
        $yearData = ['source' => 'external', 'label' => '1º Ano', 'year' => '2014', 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'grade_phase' => '1º Ano', 'school_name' => 'Escola Externa',
            'city' => 'Poxoréu', 'state' => 'MT', 'country' => 'Brasil', 'transcript_mode' => 'summary',
            'final_result' => 'Aprovado', 'workload_hours' => 817, 'school_days' => 200,
            'source_document' => 'historico.pdf', 'notes' => 'Transcrito do PDF'];
        $year = $history->years()->create($yearData + ['position' => 1]);
        $componentData = ['formation' => 'Formação Geral Básica', 'knowledge_area' => 'Síntese Curricular', 'name' => 'Síntese Global do Documento de Origem'];
        $component = $history->components()->create($componentData + ['position' => 1]);
        $recordData = ['score_label' => 'AP', 'workload_hours' => 817, 'result' => 'Aprovado', 'frequency_percentage' => 95, 'absences' => 2];
        $component->records()->create($recordData + ['student_academic_history_year_id' => $year->id]);
        $this->actingAs($admin)->get(route('people.histories.edit', [$student, $history]))
            ->assertOk()->assertSee('value="2014"', false)->assertSee('value="AP"', false)
            ->assertSee('Síntese Global do Documento de Origem')->assertSee('value="817.00"', false);
        $recordData['score_label'] = 'Aprovado por conceito';
        $yearData['id'] = $year->id;
        $this->actingAs($admin)->put(route('people.histories.update', [$student, $history]), [
            'history_version' => app(StudentHistoryEditGuard::class)->version($history->fresh()),
            'history_payload_complete' => '1',
            'school_id' => $school->id, 'title' => $history->title, 'stage' => $history->stage,
            'legal_basis' => $history->legal_basis, 'issued_place' => $history->issued_place,
            'issued_date' => '2026-01-01', 'active' => 1,
            'years' => [$yearData], 'components' => [$componentData + ['records' => [$recordData]]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('people.histories.show', [$student, $history]));
        $this->assertDatabaseHas('student_academic_history_years', ['student_academic_history_id' => $history->id, 'source' => 'external', 'year' => '2014', 'source_document' => 'historico.pdf']);
        $this->assertDatabaseHas('student_academic_history_records', $recordData);
        $this->actingAs($admin)->get(route('people.histories.edit', [$student, $history]))
            ->assertOk()->assertSee('value="Aprovado por conceito"', false)->assertSee('value="817.00"', false);
    }

    public function test_manager_can_identify_and_reuse_a_separately_registered_school_year(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id)->person;
        $academicYear = $this->activeAcademicYear($school, 'Fundamental 2026');
        $course = $academicYear->courses()->create([
            'name' => '6º Ano', 'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR, 'class_hour_minutes' => 50, 'active' => true,
        ]);
        $class = $academicYear->classes()->create(['name' => '6º Ano A', 'active' => true]);
        $class->courses()->attach($course);
        $enrollment = $class->enrollments()->create([
            'person_id' => $student->id, 'enrolled_at' => now()->startOfYear(),
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $separate = StudentAcademicHistory::query()->create([
            'person_id' => $student->id, 'school_id' => $school->id,
            'title' => 'Histórico recebido', 'stage' => 'Ensino Fundamental', 'active' => true,
        ]);
        $year = $separate->years()->create([
            'position' => 1, 'source' => 'manual', 'label' => '1ª Fase do 1º Ciclo',
            'grade_phase' => '1ª Fase do 1º Ciclo', 'year' => '2020', 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'school_name' => 'Escola Externa', 'city' => 'Bruxelas',
            'state' => 'MT', 'country' => 'Bélgica', 'transcript_mode' => 'summary',
            'final_result' => 'Aprovado', 'workload_hours' => 700,
        ]);
        $component = $separate->components()->create([
            'position' => 1, 'name' => 'Síntese Global', 'formation' => 'Formação Geral Básica',
            'knowledge_area' => 'Linguagens',
        ]);
        $component->records()->create(['student_academic_history_year_id' => $year->id, 'score_label' => 'AP']);

        $this->actingAs($manager)->get(route('student-histories.student', $student))->assertOk();
        $archived = $separate;
        $separate = StudentAcademicHistory::query()->where('person_id', $student->id)->where('is_unified', true)->sole();
        $this->assertDatabaseHas('student_academic_history_years', ['id' => $year->id, 'student_academic_history_id' => $separate->id, 'workload_hours' => 700]);
        $this->actingAs($manager)->get(route('people.histories.edit', [$student, $archived]))
            ->assertRedirect(route('people.histories.edit', [$student, $separate]));
        $this->actingAs($manager)->get(route('people.histories.edit', [$student, $separate]))
            ->assertOk()->assertSee('name="years[0][grade_number]"', false);

        $this->actingAs($manager)->put(route('people.histories.update', [$student, $separate]), [
            'history_version' => app(StudentHistoryEditGuard::class)->version($separate->fresh()),
            'history_payload_complete' => '1',
            'school_id' => $school->id, 'title' => $separate->title, 'stage' => $separate->stage,
            'active' => 1,
            'years' => [[
                'id' => $year->id,
                'source' => 'external', 'year' => '2020', 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'grade_phase' => '1ª Fase do 1º Ciclo', 'grade_number' => 1,
                'school_name' => 'Escola Externa', 'city' => 'Bruxelas', 'state' => 'MT',
                'country' => 'Bélgica', 'transcript_mode' => 'summary', 'final_result' => 'Aprovado',
                'workload_hours' => 800,
            ]],
            'components' => [[
                'name' => 'Síntese Global', 'formation' => 'Formação Geral Básica',
                'knowledge_area' => 'Linguagens', 'records' => [['score_label' => 'AP']],
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $year = $separate->years()->where('source', 'external')->sole();
        $this->assertSame(1, $year->grade_number);
        $this->assertSame(800.0, (float) $year->workload_hours);

        $this->actingAs($manager)->post(route('student-histories.import-year', [$student, 'fundamental', $year]))
            ->assertRedirect();
        $unified = StudentAcademicHistory::query()->where('person_id', $student->id)->where('is_unified', true)->firstOrFail();
        $this->assertDatabaseHas('student_academic_history_years', [
            'student_academic_history_id' => $unified->id,
            'id' => $year->id,
            'grade_number' => 1, 'workload_hours' => 800,
        ]);
        $this->assertDatabaseHas('student_academic_history_records', ['score_label' => 'AP']);
        $this->actingAs($manager)->post(route('student-histories.import-year', [$student, 'fundamental', $year]))
            ->assertRedirect();
        $this->assertSame(1, $unified->years()->whereKey($year->id)->count());

        $systemYear = $unified->years()->where('source', 'system')->firstOrFail();
        $this->actingAs($manager)->delete(route('people.histories.years.destroy', [$student, $unified, $systemYear]))
            ->assertNotFound();

        $imported = $unified->years()->whereKey($year->id)->firstOrFail();
        $this->actingAs($manager)->delete(route('people.histories.years.destroy', [$student, $unified, $imported]))
            ->assertRedirect(route('student-histories.student', $student));
        $this->assertDatabaseMissing('student_academic_history_years', ['id' => $imported->id]);
        $this->assertFalse($archived->fresh()->active);
    }

    public function test_technical_enrollment_can_create_an_independent_unified_history(): void
    {
        $school = School::query()->create([
            'name' => 'Escola Técnica',
            'city' => 'General Carneiro',
            'state' => 'MT',
            'active' => true,
        ]);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id)->person;
        $year = $this->activeAcademicYear($school, 'Educação Profissional 2025-2026');
        $course = AcademicCourse::query()->create([
            'academic_year_id' => $year->id,
            'name' => 'Técnico em Móveis',
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'modality' => AcademicCourse::MODALITY_PROFESSIONAL_TECHNOLOGICAL,
            'class_hour_minutes' => 60,
            'workload_hours' => 0,
            'active' => true,
        ]);
        $class = SchoolClass::query()->create(['academic_year_id' => $year->id, 'name' => '2025-2026', 'active' => true]);
        $class->courses()->attach($course);
        $enrollment = StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => now()->startOfYear(),
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $this->actingAs($admin)
            ->get(route('student-histories.student', $student))
            ->assertOk()
            ->assertSee('Ensino Técnico Profissionalizante');

        $this->actingAs($admin)
            ->post(route('student-histories.unified', [$student, AcademicCourse::STAGE_TECHNICAL]))
            ->assertRedirect();

        $history = StudentAcademicHistory::query()
            ->where('person_id', $student->id)
            ->where('education_stage', AcademicCourse::STAGE_TECHNICAL)
            ->firstOrFail();
        $this->assertStringContainsString('Ensino Técnico Profissionalizante', $history->title);
        $this->assertStringContainsString('Técnico em Móveis', $history->title);
        $this->assertSame('General Carneiro-Mt', $history->issued_place);
        $this->assertDatabaseHas('student_academic_history_years', [
            'student_academic_history_id' => $history->id,
            'student_enrollment_id' => $enrollment->id,
        ]);

        $catalogArea = KnowledgeArea::create(['name' => 'Móveis', 'formation' => 'Formação Técnica Profissional', 'active' => true]);
        HistoryCurriculumComponent::create([
            'knowledge_area_id' => $catalogArea->id, 'education_stage' => AcademicCourse::STAGE_TECHNICAL,
            'formation' => 'Formação Técnica Profissional', 'name' => 'Desenho Técnico', 'active' => true,
        ]);

        $this->actingAs($admin)
            ->put(route('people.histories.update', [$student, $history]), [
                'history_version' => app(StudentHistoryEditGuard::class)->version($history->fresh()),
                'history_payload_complete' => '1',
                'school_id' => $school->id,
                'title' => $history->title,
                'stage' => $history->stage,
                'legal_basis' => $history->legal_basis,
                'issued_place' => $history->issued_place,
                'issued_date' => $history->issued_date->toDateString(),
                'active' => 1,
                'years' => [[
                    'source' => 'manual',
                    'year' => '2025',
                    'stage' => 'Ensino Técnico Profissionalizante',
                    'modality' => 'Educação Profissional',
                    'grade_phase' => '1º Módulo',
                    'school_name' => 'Escola Externa',
                    'city' => 'Poxoréu',
                    'state' => 'MT',
                    'country' => 'Brasil',
                    'transcript_mode' => 'detailed',
                    'final_result' => 'Aprovado',
                    'workload_hours' => '400',
                ]],
                'components' => [[
                    'formation' => 'Formação Técnica Profissional',
                    'knowledge_area' => 'Móveis',
                    'name' => 'Desenho Técnico',
                    'records' => [[
                        'score_label' => '8,0',
                    ]],
                ]],
            ])
            ->assertRedirect(route('people.histories.show', [$student, $history]));

        $this->assertDatabaseHas('student_academic_history_records', [
            'score_label' => '8,0',
        ]);
        $this->assertDatabaseHas('student_academic_history_years', [
            'student_academic_history_id' => $history->id,
            'source' => 'manual',
            'label' => '1º Módulo',
            'grade_phase' => '1º Módulo',
        ]);
    }

    public function test_transferred_student_can_complete_external_years_and_issue_history_with_all_system_years_read_only(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola Laura Vicuña']));
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id)->person;

        $sixthYear = $this->activeAcademicYear($school, 'Ensino Fundamental 2022');
        $sixthYear->update([
            'reference_year' => 2022, 'starts_at' => '2022-01-20',
            'ends_at' => '2022-12-18', 'closed_at' => '2022-12-20',
        ]);
        $sixthCourse = $sixthYear->courses()->create([
            'name' => '6º Ano', 'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR, 'class_hour_minutes' => 50, 'active' => true,
        ]);
        $sixthClass = $sixthYear->classes()->create(['name' => '6º Ano A', 'active' => true]);
        $sixthClass->courses()->attach($sixthCourse);
        $sixthEnrollment = $sixthClass->enrollments()->create([
            'person_id' => $student->id, 'enrolled_at' => '2022-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $sixthEnrollment->courses()->attach($sixthCourse);

        $elementaryYear = $this->activeAcademicYear($school, 'Ensino Fundamental 2025');
        $elementaryYear->update([
            'reference_year' => 2025,
            'starts_at' => '2025-01-20',
            'ends_at' => '2025-12-18',
            'closed_at' => '2025-12-20',
        ]);
        $elementaryPeriod = $elementaryYear->periods()->create([
            'name' => '1º Bimestre', 'starts_at' => '2025-02-01', 'ends_at' => '2025-04-30', 'position' => 1,
        ]);
        $elementaryCourse = $elementaryYear->courses()->create([
            'name' => '9º Ano', 'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR, 'class_hour_minutes' => 50, 'active' => true,
        ]);
        $elementaryComponent = $elementaryCourse->components()->create([
            'name' => 'Matemática', 'workload_hours' => 160, 'active' => true,
        ]);
        $elementaryClass = $elementaryYear->classes()->create(['name' => '9º Ano A', 'active' => true]);
        $elementaryClass->courses()->attach($elementaryCourse);
        $elementaryEnrollment = $elementaryClass->enrollments()->create([
            'person_id' => $student->id, 'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2025-11-30',
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $elementaryEnrollment->courses()->attach($elementaryCourse);
        $assessment = DiaryAssessment::query()->create([
            'school_class_id' => $elementaryClass->id,
            'curriculum_component_id' => $elementaryComponent->id,
            'academic_period_id' => $elementaryPeriod->id,
            'title' => 'Avaliação de Matemática',
            'assessment_date' => '2025-03-10',
        ]);
        $assessment->results()->create(['student_enrollment_id' => $elementaryEnrollment->id, 'score' => 8]);

        $highYear = $this->activeAcademicYear($school, 'Ensino Médio 2026');
        $highCourse = $highYear->courses()->create([
            'name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'modality' => AcademicCourse::MODALITY_REGULAR, 'class_hour_minutes' => 50, 'active' => true,
        ]);
        $highClass = $highYear->classes()->create(['name' => '1º Ano A', 'active' => true]);
        $highClass->courses()->attach($highCourse);
        $highEnrollment = $highClass->enrollments()->create([
            'person_id' => $student->id, 'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-06-10',
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $highEnrollment->courses()->attach($highCourse);

        $this->actingAs($manager)->get(route('student-histories.student', $student))->assertOk()
            ->assertSee('action="'.route('student-histories.unified', [$student, AcademicCourse::STAGE_ELEMENTARY]).'"', false)
            ->assertSee('action="'.route('student-histories.unified', [$student, AcademicCourse::STAGE_HIGH_SCHOOL]).'"', false);
        foreach ([AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL] as $stage) {
            $this->post(route('student-histories.unified', [$student, $stage]))->assertRedirect();
        }

        $history = StudentAcademicHistory::query()->where('person_id', $student->id)
            ->where('education_stage', AcademicCourse::STAGE_ELEMENTARY)->firstOrFail();
        $this->assertSame(['6º Ano', '9º Ano'], $history->years()->where('source', 'system')->pluck('grade_phase')->all());
        $systemYear = $history->years()->where('source', 'system')->where('grade_phase', '9º Ano')->firstOrFail();
        $this->assertSame('detailed', $systemYear->transcript_mode);
        $this->assertDatabaseHas('student_academic_history_records', [
            'student_academic_history_year_id' => $systemYear->id,
            'score_label' => '-',
            'score_numeric' => null,
        ]);
        $this->get(route('people.histories.edit', [$student, $history]))->assertOk()
            ->assertSee('Séries registradas no sistema')->assertSee('6º Ano · 2022')
            ->assertSee('9º Ano · 2025')->assertDontSee('8,00');
        $this->get(route('people.histories.show', [$student, $history]))->assertOk()
            ->assertSee('Transferido')->assertDontSee('8,00');
        $highHistory = StudentAcademicHistory::query()->where('person_id', $student->id)
            ->where('education_stage', AcademicCourse::STAGE_HIGH_SCHOOL)->firstOrFail();
        $this->get(route('people.histories.edit', [$student, $highHistory]))->assertOk()
            ->assertSee('value="2º Ano"', false)
            ->assertSee('Séries registradas no sistema');

        $manualYears = collect(range(1, 8))->reject(fn (int $grade): bool => $grade === 6)->values()->map(fn (int $grade): array => [
            'source' => 'manual', 'year' => (string) (2016 + $grade),
            'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
            'grade_phase' => $grade.'º Ano', 'school_name' => 'Escola anterior',
            'city' => 'Poxoréu', 'state' => 'MT', 'country' => 'Brasil',
            'transcript_mode' => 'detailed', 'final_result' => 'Aprovado',
            'workload_hours' => 800,
        ])->all();
        $this->put(route('people.histories.update', [$student, $history]), [
            'history_version' => app(StudentHistoryEditGuard::class)->version($history->fresh()),
            'history_payload_complete' => '1',
            'school_id' => $school->id, 'title' => $history->title, 'stage' => $history->stage,
            'legal_basis' => $history->legal_basis, 'issued_place' => $history->issued_place,
            'issued_date' => $history->issued_date->toDateString(), 'active' => 1,
            'years' => [array_merge($manualYears[0], ['grade_phase' => '9º Ano'])],
        ])->assertSessionHasErrors('years.0.grade_phase');
        $this->assertSame(2, $history->years()->count());
        $this->put(route('people.histories.update', [$student, $history]), [
            'history_version' => app(StudentHistoryEditGuard::class)->version($history->fresh()),
            'history_payload_complete' => '1',
            'school_id' => $school->id, 'title' => $history->title, 'stage' => $history->stage,
            'legal_basis' => $history->legal_basis, 'issued_place' => $history->issued_place,
            'issued_date' => $history->issued_date->toDateString(), 'active' => 1,
            'years' => $manualYears,
            'components' => [[
                'formation' => 'Formação Geral Básica', 'knowledge_area' => 'Matemática', 'name' => 'Matemática',
                'records' => collect($manualYears)->map(fn () => ['score_label' => '8,0'])->all(),
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('people.histories.show', [$student, $history]));

        $this->assertSame(['1º Ano', '2º Ano', '3º Ano', '4º Ano', '5º Ano', '6º Ano', '7º Ano', '8º Ano', '9º Ano'],
            $history->fresh('years')->years->pluck('grade_phase')->all());
        $this->get(route('people.histories.edit', [$student, $history]))->assertOk()
            ->assertDontSee('value="6º Ano"', false)
            ->assertDontSee('value="9º Ano"', false);
        $this->get(route('people.histories.pdf', [$student, $history]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertDatabaseMissing('issued_documents', ['type' => 'student-academic-history']);
        Storage::fake('local');
        $student->update(['school_gender' => 'Feminino', 'school_voter_registration' => '123456789012']);
        foreach (['diretor' => 'Diretora de Teste', 'secretário' => 'Secretário de Teste'] as $position => $name) {
            Person::create(['full_name' => $name, 'active' => true])->schoolRoles()->create([
                'school_id' => $school->id, 'role' => 'gestor', 'position' => $position, 'active' => true,
            ]);
        }
        $book = app(CredentialRegistry::class)->open($manager, [
            'school_id' => $school->id, 'kind' => 'history', 'identifier' => 'HIST-1',
            'reference_year' => (int) now()->year, 'first_number' => 1, 'first_folio' => 1,
            'opened_on' => now('America/Cuiaba')->toDateString(), 'opening_term' => 'Abertura do livro de históricos.',
        ]);
        $prepare = route('people.histories.prepare-official', [$student, $history]);
        $issue = route('people.histories.register-official', [$student, $history]);
        $editPerson = route('people.edit', $student);
        $preparation = $this->get($prepare)->assertOk()
            ->assertSee('A emissão do histórico oficial está bloqueada')
            ->assertDontSee('data-operation-alert="O histórico não foi registrado"', false)
            ->assertSee('Falta cadastrar o documento de identidade.')
            ->assertSee('Basta preencher os dados do documento.')
            ->assertSee('href="'.$editPerson.'#school-cin-confirmed"', false)
            ->assertDontSee('Selecione a nacionalidade.')
            ->assertDontSee('Informe o município de nascimento.');
        $this->get($editPerson)->assertOk()->assertSee('id="school-cin-confirmed"', false);
        $data = ['expected_version' => $preparation->viewData('version'), 'registry_book_id' => $book->id];
        $this->post($issue, $data + ['signature_mode' => 'physical', 'issuance_token' => (string) Str::uuid()])
            ->assertRedirect($prepare)->assertSessionHasErrorsIn('historyIdentity', ['school-cin-confirmed']);
        $this->get($prepare)->assertOk()
            ->assertSee('data-operation-alert="O histórico não foi registrado"', false)
            ->assertSee('href="'.$editPerson.'#school-cin-confirmed"', false);
        $this->assertDatabaseMissing('issued_documents', ['type' => 'student-academic-history']);

        $student->update(['school_cin_confirmed' => true, 'birth_state' => null]);
        $this->get($prepare)->assertOk()
            ->assertSee('Selecione a UF de nascimento.')
            ->assertSee('href="'.$editPerson.'#birth_state"', false)
            ->assertDontSee('Falta cadastrar o documento de identidade.');

        $student->update(['birth_state' => 'MT']);
        $preparation = $this->get($prepare)->assertOk()
            ->assertDontSee('A emissão do histórico oficial está bloqueada')
            ->assertSee('Gerar prévia temporária')->assertSee('Física')->assertSee('Digital')
            ->assertSee('Registrar e Imprimir')->assertSee('protocolo de recebimento assinado')->assertSee('HIST-1');
        $data['expected_version'] = $preparation->viewData('version');
        $this->post($issue, $data + ['signature_mode' => 'physical', 'issuance_token' => (string) Str::uuid()])->assertRedirectContains('/livro-digital/registros/');
        $this->post($issue, $data + ['signature_mode' => 'digital', 'issuance_token' => (string) Str::uuid()])->assertRedirectContains('/livro-digital/registros/');
        $this->assertDatabaseCount('credential_registrations', 2);
        $digital = IssuedDocument::where('type', 'student-academic-history')->latest('id')->firstOrFail();
        $this->assertNotNull($digital->file_sha256);
        $this->get(route('credential-registry.entry', $digital->registration))->assertOk()
            ->assertSee('Abrir PDF original')->assertSee('VALIDAR do ITI')->assertSee('protocolo assinado');
        $this->get(route('credential-registry.original', $digital->registration))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $elementaryEnrollment->update(['transferred_at' => '2025-12-18']);
        app(UnifiedStudentHistorySynchronizer::class)->synchronize(
            $student, $school->id, $manager->person_id, AcademicCourse::STAGE_ELEMENTARY
        );
        $systemYear = $history->years()->where('source', 'system')->where('grade_phase', '9º Ano')->firstOrFail();
        $this->assertDatabaseHas('student_academic_history_records', [
            'student_academic_history_year_id' => $systemYear->id,
            'score_label' => '8,00',
        ]);
    }

    public function test_high_school_completion_requires_verified_dates_and_preserves_partial_history(): void
    {
        $school = School::query()->create($this->officialSchoolData());
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id)->person;
        $history = app(UnifiedStudentHistorySynchronizer::class)->synchronize($student, $school->id, $manager->person_id, AcademicCourse::STAGE_HIGH_SCHOOL);
        foreach (range(1, 3) as $grade) {
            $history->years()->create(['source' => 'manual', 'position' => $grade, 'year' => (string) (2022 + $grade),
                'label' => $grade.'º Ano', 'grade_number' => $grade, 'stage' => 'Ensino Médio', 'modality' => 'Regular',
                'school_name' => 'Escola de origem', 'transcript_mode' => 'detailed', 'final_result' => $grade === 3 ? 'Cursando' : 'Aprovado']);
        }
        $prepare = route('people.histories.prepare-official', [$student, $history]);
        $this->actingAs($manager)->get($prepare)->assertOk()->assertDontSee('Preencha os dados de ingresso');
        $history->years()->where('grade_number', 3)->update(['final_result' => 'Aprovado']);
        $this->get($prepare)->assertOk()->assertSee('Preencha os dados de ingresso');
        $details = ['school_id' => $school->id, 'title' => $history->title, 'active' => 1,
            'course_entered_on' => '2023-02-15', 'course_entry_method' => 'Transferência conferida', 'course_entry_year' => 2023,
            'course_entry_semester' => 1];
        $edit = route('people.histories.details.update', [$student, $history]);
        $this->put($edit, $details + ['course_completed_on' => '2023-02-14'])->assertSessionHasErrors('course_completed_on');
        $this->put($edit, $details + ['course_completed_on' => '2025-12-19'])->assertSessionHasNoErrors();
        $this->assertSame('2025-12-19', $history->fresh()->highSchoolCompletionDetails()['completed_on']);
        $this->get($prepare)->assertOk()->assertDontSee('Preencha os dados de ingresso');
        $this->get(route('people.histories.pdf', [$student, $history]))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_closed_system_year_shows_recorded_grades_even_when_final_result_is_pending(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola Laura Vicuña']));
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id)->person;
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $year = $this->activeAcademicYear($school, 'Ensino Fundamental 2025');
        $year->update([
            'reference_year' => 2025,
            'starts_at' => '2025-01-20',
            'ends_at' => '2025-12-18',
        ]);
        $period = $year->periods()->create([
            'name' => '1º Bimestre', 'starts_at' => '2025-02-01', 'ends_at' => '2025-04-30', 'position' => 1,
        ]);
        $course = $year->courses()->create([
            'name' => '9º Ano', 'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR, 'class_hour_minutes' => 50, 'active' => true,
        ]);
        $component = $course->components()->create(['name' => 'Matemática', 'workload_hours' => 160, 'active' => true]);
        $class = $year->classes()->create(['name' => '9º Ano A', 'active' => true]);
        $class->courses()->attach($course);
        $enrollment = $class->enrollments()->create([
            'person_id' => $student->id, 'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);
        $assessment = DiaryAssessment::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'title' => 'Avaliação de Matemática',
            'assessment_date' => '2025-03-10',
        ]);
        $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => 8]);

        $synchronizer = app(UnifiedStudentHistorySynchronizer::class);
        $history = $synchronizer->synchronize($student, $school->id, $manager->person_id, AcademicCourse::STAGE_ELEMENTARY);
        $systemYear = $history->years()->where('student_enrollment_id', $enrollment->id)->firstOrFail();
        $this->assertSame('Cursando', $systemYear->final_result);
        $this->assertNull($systemYear->records()->firstOrFail()->score_numeric);

        $year->update(['closed_at' => '2025-12-20']);
        $this->actingAs($manager)->get(route('student-histories.student', $student))
            ->assertOk()->assertSee('Atualização automática')
            ->assertDontSee('Atualizar dados das matrículas')
            ->assertDontSee('Estudante matriculado');
        $this->assertSame('8,00', $systemYear->records()->firstOrFail()->score_label);
        $this->actingAs($manager)->get(route('people.histories.show', [$student, $history]))
            ->assertOk()->assertSee('8,00')->assertSee('Em apuração');
        $systemYear = $history->years()->where('student_enrollment_id', $enrollment->id)->firstOrFail();
        $this->assertSame('Em Apuração', $systemYear->final_result);
        $this->assertSame('8,00', $systemYear->records()->firstOrFail()->score_label);
        $this->assertNull($enrollment->fresh()->final_result_status);
    }

    public function test_school_life_shows_last_school_day_as_exit_for_approved_closed_year(): void
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola Laura Vicuña']));
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id)->person;
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $year = $this->activeAcademicYear($school, 'Ensino Fundamental 2025');
        $year->update([
            'reference_year' => 2025,
            'starts_at' => '2025-01-20',
            'ends_at' => '2025-12-20',
            'closed_at' => '2025-12-21',
        ]);
        foreach ([['2025-12-17', true], ['2025-12-18', true], ['2025-12-19', false]] as [$date, $isSchoolDay]) {
            $year->days()->create([
                'date' => $date,
                'type' => CalendarDay::TYPE_SCHOOL_DAY,
                'counts_as_school_day' => $isSchoolDay,
            ]);
        }
        $class = $year->classes()->create(['name' => '9º Ano', 'active' => true]);
        $enrollment = $class->enrollments()->create([
            'person_id' => $student->id,
            'enrolled_at' => '2025-01-20',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
            'final_result_status' => StudentEnrollment::FINAL_APPROVED,
        ]);

        $this->assertNull($enrollment->transferred_at);
        $this->assertSame('2025-12-18', $enrollment->exitDate()?->toDateString());
        $this->actingAs($manager)->get(route('people.student-map.show', $student))
            ->assertOk()
            ->assertSee('<span class="badge badge-info">Ano letivo encerrado</span>', false)
            ->assertSeeText('Aprovado')
            ->assertSeeText('18/12/2025')
            ->assertDontSee('Boletim atual');
    }

    public function test_new_external_history_needs_only_issuing_school_and_study_years(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create($this->officialSchoolData([
            'name' => 'Escola Emissora',
            'city' => 'Poxoréu',
            'state' => 'MT',
        ]));
        $student = Person::query()->create(['full_name' => 'Estudante com histórico externo']);

        $this->actingAs($administrator)->get(route('people.histories.create', $student))
            ->assertOk()
            ->assertDontSee('Identificação geral do histórico recebido.')
            ->assertDontSee('name="legal_basis"', false)
            ->assertDontSee('Jarudore / Poxoréu-MT');

        $yearData = [
            'year' => '2015',
            'stage' => 'Ensino Fundamental',
            'grade_phase' => '1º Ano',
            'modality' => 'Regular',
            'school_name' => 'Escola de origem',
            'city' => 'Belford Roxo',
            'state' => 'RJ',
            'transcript_mode' => 'summary',
            'final_result' => 'Aprovado',
            'workload_hours' => '800',
        ];
        $this->actingAs($administrator)->post(route('people.histories.store', $student), [
            'school_id' => $school->id,
            'legal_basis' => 'Texto enviado fora do formulário',
            'issued_place' => 'Local inventado',
            'years' => [$yearData],
        ])->assertRedirect();

        $history = StudentAcademicHistory::query()->where('person_id', $student->id)->sole();
        $this->assertSame($school->id, $history->school_id);
        $this->assertSame('Ensino Fundamental', $history->stage);
        $this->assertTrue($history->is_unified);
        $this->assertSame('fundamental', $history->education_stage);
        $this->assertStringNotContainsString('Texto enviado fora do formulário', $history->legal_basis);
        $this->assertNotNull($history->issued_date);
        $this->assertSame('Poxoréu-Mt', $history->issued_place);
        $this->assertTrue($history->active);

        $yearData['id'] = $history->years()->sole()->id;
        $this->actingAs($administrator)->put(route('people.histories.update', [$student, $history]), [
            'history_version' => app(StudentHistoryEditGuard::class)->version($history->fresh()),
            'history_payload_complete' => '1',
            'school_id' => $school->id,
            'title' => $history->title,
            'stage' => $history->stage,
            'legal_basis' => '',
            'issued_place' => '',
            'issued_date' => '',
            'active' => 1,
            'years' => [$yearData],
        ])->assertRedirect(route('people.histories.show', [$student, $history]));

        $this->assertNull($history->fresh()->legal_basis);
        $this->assertSame('Poxoréu-Mt', $history->fresh()->issued_place);
    }

    public function test_student_cannot_start_history_for_a_stage_without_an_enrollment(): void
    {
        $school = School::query()->create(['name' => 'Escola Fundamental', 'active' => true]);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id)->person;
        $year = $this->activeAcademicYear($school, 'Ensino Fundamental '.now()->year);
        $course = AcademicCourse::query()->create([
            'academic_year_id' => $year->id,
            'name' => '6º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR,
            'class_hour_minutes' => 60,
            'workload_hours' => 0,
            'active' => true,
        ]);
        $class = SchoolClass::query()->create(['academic_year_id' => $year->id, 'name' => '6º Ano A', 'active' => true]);
        $class->courses()->attach($course);
        $enrollment = StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => now()->startOfYear(),
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $this->actingAs($admin)
            ->get(route('student-histories.student', $student))
            ->assertOk()
            ->assertSee('Esta etapa será liberada quando houver matrícula do estudante nela, inclusive transferida ou encerrada.');

        $this->actingAs($admin)
            ->post(route('student-histories.unified', [$student, AcademicCourse::STAGE_HIGH_SCHOOL]))
            ->assertSessionHasErrors('stage');

        $this->assertDatabaseMissing('student_academic_histories', [
            'person_id' => $student->id,
            'education_stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
        ]);

        $this->actingAs($admin)
            ->post(route('student-histories.unified', [$student, AcademicCourse::STAGE_ELEMENTARY]))
            ->assertRedirect();
    }

    public function test_student_life_view_hides_secretarial_actions_from_the_student(): void
    {
        $school = School::query()->create(['name' => 'Escola do Estudante', 'active' => true]);
        $studentUser = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = $this->activeAcademicYear($school, 'Educação Básica');
        $class = SchoolClass::query()->create(['academic_year_id' => $year->id, 'name' => '9º Ano', 'active' => true]);
        StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $studentUser->person_id,
            'enrolled_at' => now()->startOfYear(),
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($studentUser)
            ->get(route('people.student-map.show', $studentUser->person_id))
            ->assertOk()
            ->assertSee('<span class="badge badge-success">Cursando</span>', false)
            ->assertSee('Boletim')
            ->assertDontSee('Ficha individual');
    }

    public function test_dashboard_centers_five_weeks_and_lists_ten_days_of_birthdays_and_events_across_new_year(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 23:30:00', 'America/Cuiaba'));
        $school = School::query()->create(['name' => 'Escola da agenda', 'active' => true]);
        $otherSchool = School::query()->create(['name' => 'Outra escola da agenda', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $manager->person->update(['birth_date' => '1980-06-01']);

        foreach (['12-22', '12-23', '12-27', '01-01', '01-02'] as $birthday) {
            $person = Person::query()->create([
                'full_name' => 'Aniversário '.$birthday,
                'birth_date' => '2000-'.$birthday,
                'active' => true,
            ]);
            $person->schoolRoles()->create(['school_id' => $school->id, 'role' => PersonSchoolRole::ROLE_STUDENT, 'active' => true]);
        }

        $year = $school->academicYears()->create(['name' => 'Calendário de dezembro', 'reference_year' => 2026, 'starts_at' => '2026-01-01', 'ends_at' => '2026-12-31', 'active' => true]);
        $nextYear = $school->academicYears()->create(['name' => 'Calendário de janeiro', 'reference_year' => 2027, 'starts_at' => '2027-01-01', 'ends_at' => '2027-12-31', 'active' => true]);
        $otherYear = $otherSchool->academicYears()->create(['name' => 'Calendário de outra escola', 'reference_year' => 2026, 'starts_at' => '2026-01-01', 'ends_at' => '2026-12-31', 'active' => true]);
        $year->periods()->create(['name' => 'Último bimestre', 'position' => 4, 'starts_at' => '2026-10-01', 'ends_at' => '2026-12-23']);

        foreach ([
            [$year, '2026-12-22', CalendarDay::TYPE_HOLIDAY, 'Data anterior'],
            [$year, '2026-12-23', CalendarDay::TYPE_CLASS_COUNCIL, 'Conselho de hoje'],
            [$year, '2026-12-24', CalendarDay::TYPE_FINAL_VACATION, 'Férias coletivas'],
            [$year, '2026-12-25', CalendarDay::TYPE_FINAL_VACATION, 'Férias coletivas'],
            [$year, '2026-12-26', CalendarDay::TYPE_WEEKEND, 'Fim de semana'],
            [$year, '2026-12-28', CalendarDay::TYPE_TRAINING, 'Planejamento docente'],
            [$year, '2026-12-29', CalendarDay::TYPE_MEMORY, 'Memória da escola'],
            [$year, '2026-12-30', CalendarDay::TYPE_OTHER, 'Evento da comunidade'],
            [$nextYear, '2027-01-01', CalendarDay::TYPE_PARENT_MEETING, 'Reunião de janeiro'],
            [$nextYear, '2027-01-02', CalendarDay::TYPE_OTHER, 'Data posterior'],
            [$otherYear, '2026-12-24', CalendarDay::TYPE_HOLIDAY, 'Data de outra escola'],
        ] as [$calendar, $date, $type, $title]) {
            $calendar->days()->create(['date' => $date, 'type' => $type, 'title' => $title, 'counts_as_school_day' => false]);
        }

        $response = $this->actingAs($manager)
            ->get(route('dashboard', ['calendar_month' => '2026-10']))
            ->assertOk()
            ->assertSeeInOrder(['Aniversariantes nos próximos 10 dias', '23/12 a 01/01', 'Outras datas do calendário'])
            ->assertSee(route('dashboard.calendar', ['calendar_month' => '2026-12']))
            ->assertDontSee('Data de outra escola');

        $weeks = $response->viewData('calendarGrid')['weeks'];
        $this->assertCount(5, $weeks);
        $this->assertSame('2026-12-06', $weeks[0]->first()['date']->toDateString());
        $this->assertSame('2026-12-20', $weeks[2]->first()['date']->toDateString());
        $this->assertSame('2027-01-09', $weeks[4]->last()['date']->toDateString());
        $this->assertTrue($weeks[3]->contains(fn (array $day) => $day['date']->toDateString() === '2027-01-01' && $day['has_birthdays']));
        $this->assertMatchesRegularExpression('/datetime="2026-12-23"\s+aria-current="date"/', $response->getContent());
        $this->assertSame(['Aniversário 12-23', 'Aniversário 12-27', 'Aniversário 01-01'], $response->viewData('upcomingBirthdays')->pluck('full_name')->all());

        $events = $response->viewData('upcomingEvents');
        $this->assertSame(['Conselho de hoje', 'Término de Último Bimestre', 'Férias coletivas', 'Planejamento docente', 'Memória da escola', 'Evento da comunidade', 'Reunião de janeiro'], $events->pluck('title')->all());
        $this->assertSame('2026-12-25', $events[2]['end']->toDateString());

        $this->get(route('dashboard.calendar', ['calendar_month' => '2026-11']))
            ->assertOk()
            ->assertViewHas('agendaEndsAt', fn ($date): bool => $date->toDateString() === '2027-01-01')
            ->assertSee('Reunião de janeiro');
    }

    public function test_dashboard_limits_month_calendars_to_manager_schools(): void
    {
        $liceu = School::query()->create(['name' => 'Liceu Pedagógico São Francisco de Assis', 'active' => true]);
        $laura = School::query()->create(['name' => 'Escola Laura Vicuña', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $liceu->id);
        $manager->person->schoolRoles()->create([
            'school_id' => $laura->id,
            'role' => PersonSchoolRole::ROLE_TEACHER,
            'active' => true,
        ]);

        $liceuYear = $this->activeAcademicYear($liceu, 'Calendário Liceu');
        $lauraYear = $this->activeAcademicYear($laura, 'Calendário Laura');

        $this->calendarDay($liceuYear, 'Dia do Liceu');
        $this->calendarDay($lauraYear, 'Dia da Laura');

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Calendário Liceu')
            ->assertSee('Dia do Liceu')
            ->assertDontSee('Calendário Laura')
            ->assertDontSee('Dia da Laura');
    }

    public function test_dashboard_shows_month_calendars_linked_to_teacher_student_and_employee_roles(): void
    {
        $liceu = School::query()->create(['name' => 'Liceu Pedagógico São Francisco de Assis', 'active' => true]);
        $laura = School::query()->create(['name' => 'Escola Laura Vicuña', 'active' => true]);
        $liceuYear = $this->activeAcademicYear($liceu, 'Calendário do Liceu');
        $lauraYear = $this->activeAcademicYear($laura, 'Calendário da Laura');

        $this->calendarDay($liceuYear, 'Dia letivo do Liceu');
        $this->calendarDay($lauraYear, 'Dia letivo da Laura');

        foreach ([PersonSchoolRole::ROLE_TEACHER, PersonSchoolRole::ROLE_STUDENT, PersonSchoolRole::ROLE_EMPLOYEE] as $role) {
            $user = $this->userWithRole($role, $liceu->id);

            $this->actingAs($user)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertSee('Calendário do Liceu')
                ->assertSee('Dia letivo do Liceu')
                ->assertDontSee('Calendário da Laura')
                ->assertDontSee('Dia letivo da Laura');
        }
    }

    public function test_inactive_incomplete_person_cannot_receive_role(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola Teste', 'active' => true]);
        $person = Person::query()->create([
            'full_name' => 'Pessoa Inativa Sem Identidade',
            'active' => false,
        ]);

        $this->actingAs($admin)
            ->post(route('people.roles.store', $person), [
                'school_id' => $school->id,
                'role' => PersonSchoolRole::ROLE_STUDENT,
                'active' => '1',
                'started_at' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('person');

        $this->assertDatabaseMissing('person_school_roles', [
            'person_id' => $person->id,
            'school_id' => $school->id,
        ]);
    }

    public function test_inactive_incomplete_person_record_pdf_is_not_issued(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $person = Person::query()->create([
            'full_name' => 'Pessoa Inativa Sem Documento',
            'active' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('people.pdf', $person))
            ->assertRedirect(route('people.show', $person))
            ->assertSessionHas('status', 'Não é possível emitir documento de pessoa inativa sem CPF.');

        $this->assertDatabaseMissing('issued_documents', [
            'person_id' => $person->id,
            'type' => 'person-record',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function officialSchoolData(array $overrides = []): array
    {
        static $sequence = 0;

        $sequence++;

        return array_merge([
            'name' => 'Escola Oficial '.$sequence,
            'legal_name' => 'Centro Tecnico Juvenil de Jarudore',
            'cnpj' => str_pad((string) $sequence, 14, '0', STR_PAD_LEFT),
            'inep' => str_pad((string) $sequence, 8, '0', STR_PAD_LEFT),
            'founded_at' => '1990-10-04',
            'phone' => '(66) 99613-6796',
            'address' => 'Rua de Teste',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-000',
            'email' => 'ctjj.mt@gmail.com',
            'website' => 'https://ctjj.org',
            'letterhead_text' => 'Credenciamento e autorizacao vigentes.',
            'document_authorizations' => array_fill_keys(['accreditation', 'fundamental', 'medio', 'fundamental_regular', 'medio_regular'], ['act' => 'Ato escolar de teste', 'published_on' => '2020-01-01', 'starts_on' => '2020-01-01']),
            'address' => 'Av. Sao Joao',
            'district' => 'Jarudore',
            'number' => 's/n',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-970',
            'active' => true,
        ], $overrides);
    }

    private function userWithRole(string $role, ?int $schoolId = null): User
    {
        $person = Person::query()->create([
            'full_name' => 'Pessoa '.$role,
            'institutional_email' => str($role)->ascii()->slug()->value().'@ctjj.org',
            'cpf' => fake()->numerify('###########'),
            'birth_date' => '1990-01-01',
            'birth_city' => 'Poxoreu',
            'birth_state' => 'MT',
            'nationality' => 'Brasileira',
            'mother_name' => 'Maria da Silva',
            'father_name' => 'José da Silva',
            'phone' => '(65) 99999-0000',
            'address' => 'Rua de Teste',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-000',
            'profile_completed_at' => now(),
        ]);

        $person->schoolRoles()->create([
            'school_id' => $schoolId,
            'role' => $role,
            'active' => true,
        ]);

        return User::factory()->create([
            'person_id' => $person->id,
            'email' => $person->institutional_email,
        ]);
    }

    private function activeAcademicYear(School $school, string $name): AcademicYear
    {
        return AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => $name,
            'reference_year' => now()->year,
            'starts_at' => now()->startOfYear()->toDateString(),
            'ends_at' => now()->endOfYear()->toDateString(),
            'minimum_school_days' => 200,
            'active' => true,
        ]);
    }

    private function calendarDay(AcademicYear $academicYear, string $title): CalendarDay
    {
        return CalendarDay::query()->create([
            'academic_year_id' => $academicYear->id,
            'date' => today('America/Cuiaba')->toDateString(),
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
            'title' => $title,
        ]);
    }
}
