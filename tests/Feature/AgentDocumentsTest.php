<?php

namespace Tests\Feature;

use App\Mail\AgentDocumentsMail;
use App\Mail\Transport\GraphTransport;
use App\Models\AgentDocument;
use App\Models\AuditLog;
use App\Models\Collector;
use App\Models\DocumentSpace;
use App\Models\HealthZone;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class AgentDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Collector $agent;

    private Collector $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');
        $zone = HealthZone::create(['code' => '1', 'name' => 'Tchaourou']);
        $this->team = Team::create(['code' => '27-48', 'name' => 'Akinlabi & Alagbe', 'health_zone_id' => $zone->id]);
        $this->agent = Collector::create(['code' => '27', 'name' => 'Akinlabi Rachidi', 'team_id' => $this->team->id, 'health_zone_id' => $zone->id, 'is_active' => true]);
        $this->partner = Collector::create(['code' => '48', 'name' => 'Alagbe Kafayath', 'team_id' => $this->team->id, 'health_zone_id' => $zone->id, 'is_active' => true]);
    }

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function space(array $attributes = []): DocumentSpace
    {
        return DocumentSpace::create($attributes + ['name' => 'Paiement Round 2', 'linked_to_survey' => true]);
    }

    private function unlock(DocumentSpace $space): void
    {
        $this->post(route('documents.public.unlock', $space->token), ['pin' => $space->pin]);
    }

    private function pdf(string $name = 'facture.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 120, 'application/pdf');
    }

    public function test_pi_creates_a_space_other_roles_cannot(): void
    {
        $pi = $this->user(User::ROLE_PI);
        $this->actingAs($pi)->get(route('document-spaces.index'))->assertOk()->assertSee('Nouvel espace de dépôt');
        $this->actingAs($pi)->post(route('document-spaces.store'), ['name' => 'Paiement', 'linked_to_survey' => '1'])->assertRedirect();

        $space = DocumentSpace::firstOrFail();
        $this->assertSame(40, strlen($space->token));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $space->pin);
        $this->actingAs($pi)->get(route('document-spaces.show', $space))->assertOk()
            ->assertSee($space->publicUrl())->assertSee($space->pin)->assertSee('Suivi par agent');

        $this->actingAs($this->user(User::ROLE_READER))->get(route('document-spaces.index'))->assertRedirect(route('dashboard'));
        $this->actingAs($this->user(User::ROLE_READER))->post(route('document-spaces.store'), ['name' => 'X'])->assertRedirect();
        $this->assertSame(1, DocumentSpace::count());
    }

    public function test_agent_unlocks_with_pin_and_uploads_invoice_and_report(): void
    {
        $space = $this->space();
        $url = route('documents.public.show', $space->token);

        $this->get($url)->assertOk()->assertSee('Code PIN de l\'espace', false)->assertDontSee('Déposer mes documents');
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [$this->pdf()]])->assertForbidden();

        $this->unlock($space);
        $this->get($url)->assertOk()->assertSee('Déposer mes documents')->assertSee('Akinlabi Rachidi (27)');

        // Agent et type obligatoires ; format refusé.
        $this->from($url)->post(route('documents.public.upload', $space->token), ['type' => 'facture', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('collector_id');
        $this->from($url)->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('type');
        $this->from($url)->post(route('documents.public.upload', $space->token), [
            'collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')],
        ])->assertSessionHasErrors('files.0');

        $this->post(route('documents.public.upload', $space->token), [
            'collector_id' => $this->agent->id, 'type' => 'facture', 'comment' => 'Novembre', 'files' => [$this->pdf()],
        ])->assertRedirect($url)->assertSessionHas('success');
        $this->post(route('documents.public.upload', $space->token), [
            'collector_id' => $this->agent->id, 'type' => 'rapport',
            'files' => [UploadedFile::fake()->image('page1.jpg'), UploadedFile::fake()->create('rapport.docx', 50, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')],
        ])->assertRedirect($url);

        $this->assertSame(3, AgentDocument::count());
        $invoice = AgentDocument::where('type', 'facture')->firstOrFail();
        $this->assertSame([$this->agent->id, $this->team->id, 'Novembre', 'recu'], [$invoice->collector_id, $invoice->team_id, $invoice->comment, $invoice->status]);
        Storage::disk('local')->assertExists($invoice->path);

        // L'agent revoit ses dépôts sur cet appareil ; un autre appareil ne voit rien.
        $this->get($url)->assertSee('Mes dépôts sur cet appareil')->assertSee('facture.pdf')->assertSee('rapport.docx');
        $this->flushSession();
        $this->travel(2)->minutes(); // limite de requêtes par minute (throttle) remise à zéro
        $this->unlock($space);
        $this->get($url)->assertDontSee('facture.pdf')->assertSee('Aucun document déposé depuis cet appareil');
    }

    public function test_person_outside_the_list_gives_a_free_name(): void
    {
        $space = $this->space();
        $this->unlock($space);
        $this->post(route('documents.public.upload', $space->token), ['author_name' => 'Superviseur Dossou', 'type' => 'rapport', 'files' => [$this->pdf('r.pdf')]])
            ->assertSessionHasNoErrors();

        $document = AgentDocument::firstOrFail();
        $this->assertSame([null, 'Superviseur Dossou'], [$document->collector_id, $document->author_name]);
    }

    public function test_other_project_defines_its_own_teams_chosen_at_upload(): void
    {
        $pi = $this->user(User::ROLE_PI);
        $space = $this->space(['name' => 'Projet paludisme', 'linked_to_survey' => false]);
        $show = route('document-spaces.show', $space);
        $this->actingAs($pi)->get($show)->assertOk()->assertSee('Binômes du projet')->assertDontSee('Suivi par agent');

        // Un binôme par ligne, membres après deux-points ; même nom : membres mis à jour.
        $this->actingAs($pi)->from($show)->post(route('document-spaces.teams.store', $space), [
            'teams' => "Binôme A : Jean Dossou, Awa Koné\n\nBinôme B\n",
        ])->assertRedirect($show)->assertSessionHas('success');
        $this->actingAs($pi)->post(route('document-spaces.teams.store', $space), ['teams' => 'binôme a : Jean Dossou ; Rita Agbo']);
        $this->assertSame(['Binôme A' => 'Jean Dossou, Rita Agbo', 'Binôme B' => null], $space->teams()->pluck('members', 'name')->all());
        [$a, $b] = $space->teams()->get()->all();

        // Espace de l'enquête : pas de binômes propres.
        $this->actingAs($pi)->post(route('document-spaces.teams.store', $this->space()), ['teams' => 'X'])->assertNotFound();

        // Dépôt : chacun choisit son nom parmi les membres (ou binôme + nom libre), seulement dans cet espace.
        auth()->logout();
        $this->unlock($space);
        $url = route('documents.public.show', $space->token);
        $this->get($url)->assertSee('Votre nom')->assertSee('Rita Agbo · Binôme A')->assertSee('Vous n\'êtes pas dans la liste', false);
        $this->from($url)->post(route('documents.public.upload', $space->token), ['type' => 'facture', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('member');
        $this->from($url)->post(route('documents.public.upload', $space->token), ['author_name' => 'Hors liste', 'type' => 'facture', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('space_team_id');
        $this->from($url)->post(route('documents.public.upload', $space->token), ['member' => $a->id.'|5', 'type' => 'facture', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('member');
        $other = $this->space(['linked_to_survey' => false])->teams()->create(['name' => 'Ailleurs', 'members' => 'X']);
        $this->from($url)->post(route('documents.public.upload', $space->token), ['member' => $other->id.'|0', 'type' => 'facture', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('member');
        $this->from($url)->post(route('documents.public.upload', $space->token), ['author_name' => 'X', 'space_team_id' => $other->id, 'type' => 'facture', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('space_team_id');

        // Jean : facture et rapport ; Rita : facture seulement ; Sena : hors liste, rapport du binôme B.
        foreach ([['member' => $a->id.'|0', 'type' => 'facture'], ['member' => $a->id.'|0', 'type' => 'rapport'], ['member' => $a->id.'|1', 'type' => 'facture'],
            ['space_team_id' => $b->id, 'author_name' => 'Sena Houssou', 'type' => 'rapport']] as $upload) {
            $this->post(route('documents.public.upload', $space->token), $upload + ['files' => [$this->pdf()]])->assertSessionHasNoErrors();
        }
        $document = AgentDocument::firstOrFail();
        $this->assertSame([$a->id, 'Jean Dossou', 'Binôme A'], [$document->space_team_id, $document->author_name, $document->teamLabel()]);
        $this->assertSame('Binome-A/Jean-Dossou', $document->folderName());

        // Suivi individuel : chaque membre a sa ligne (facture et rapport), filtre par personne.
        $this->actingAs($pi)->get($show)->assertSee('1 / 3 personne(s) avec facture et rapport')->assertSee('Sena Houssou')->assertSee('hors liste');
        $this->actingAs($pi)->get(route('document-spaces.show', [$space, 'incomplets' => 1]))->assertSee('Rita Agbo')->assertSee('Sena Houssou')
            ->assertDontSee('Documents de Jean Dossou');
        $this->assertSame(2, $this->actingAs($pi)->get(route('document-spaces.show', [$space, 'space_team_id' => $a->id, 'author' => 'jean dossou']))->viewData('documents')->total());
        $this->actingAs($pi)->get(route('document-spaces.show', [$space, 'space_team_id' => $b->id, 'type' => 'facture']))->assertSee('Aucun document pour ces filtres');
        $this->actingAs($pi)->put(route('document-spaces.teams.update', [$space, $b]), ['name' => 'Binôme A'])->assertSessionHasErrors('name');
        $this->actingAs($pi)->put(route('document-spaces.teams.update', [$space, $b]), ['name' => 'Binôme C', 'members' => 'Paul, Paul , Rita'])->assertSessionHasNoErrors();
        $this->assertSame(['Binôme C', 'Paul, Rita'], [$b->fresh()->name, $b->fresh()->members]);
        $this->actingAs($pi)->put(route('document-spaces.teams.update', [$space, $other]), ['name' => 'Z'])->assertNotFound();
        $this->actingAs($pi)->delete(route('document-spaces.teams.destroy', [$space, $a]))->assertSessionHas('success');
        $this->assertNull($document->fresh()->space_team_id);
    }

    public function test_teams_are_listed_in_numeric_order(): void
    {
        $pi = $this->user(User::ROLE_PI);
        $space = $this->space(['linked_to_survey' => false]);
        $this->actingAs($pi)->post(route('document-spaces.teams.store', $space), ['teams' => "Binôme 10 : Dix\nBinôme 2 : Deux\nBinôme 1 : Un"]);

        $this->actingAs($pi)->get(route('document-spaces.show', $space))->assertSeeInOrder(['Documents de Un', 'Documents de Deux', 'Documents de Dix']);
        auth()->logout();
        $this->unlock($space);
        $this->get(route('documents.public.show', $space->token))->assertSeeInOrder(['Un · Binôme 1', 'Deux · Binôme 2', 'Dix · Binôme 10']);
    }

    public function test_viewer_data_inline_files_and_review_from_the_viewer(): void
    {
        $space = $this->space();
        $this->unlock($space);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [$this->pdf()]]);
        $this->post(route('documents.public.upload', $space->token), [
            'collector_id' => $this->agent->id, 'type' => 'rapport',
            'files' => [UploadedFile::fake()->image('page.jpg'), UploadedFile::fake()->create('rapport.docx', 20, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')],
        ]);
        [$pdf, $image, $word] = AgentDocument::orderBy('id')->get()->all();
        $pi = $this->user(User::ROLE_PI);

        $this->actingAs($pi)->get(route('document-spaces.show', $space))->assertOk()
            ->assertSee('data-doc-viewer', false)->assertSee('data-kind="pdf"', false)->assertSee('data-kind="image"', false)
            ->assertSee('data-kind="other"', false)->assertSee('Visionner les 3 documents');

        // PDF et image affichés (visionneuse), Word téléchargé ; téléchargement forcé sur demande.
        $this->assertStringStartsWith('inline', $this->actingAs($pi)->get(route('document-spaces.file', [$space, $pdf]))->headers->get('content-disposition'));
        $this->assertStringStartsWith('inline', $this->actingAs($pi)->get(route('document-spaces.file', [$space, $image]))->headers->get('content-disposition'));
        $this->assertStringStartsWith('attachment', $this->actingAs($pi)->get(route('document-spaces.file', [$space, $word]))->headers->get('content-disposition'));
        $this->assertStringStartsWith('attachment', $this->actingAs($pi)->get(route('document-spaces.file', [$space, $pdf, 'telecharger' => 1]))->headers->get('content-disposition'));

        // Revue depuis la visionneuse : réponse JSON.
        $this->actingAs($pi)->putJson(route('document-spaces.review', [$space, $pdf]), ['status' => 'valide'])->assertOk()
            ->assertJson(['status' => 'valide', 'label' => 'Validé']);
        $this->actingAs($pi)->putJson(route('document-spaces.review', [$space, $image]), ['status' => 'a_refaire'])->assertUnprocessable()
            ->assertJsonValidationErrors('review_note');
        $this->actingAs($pi)->putJson(route('document-spaces.review', [$space, $image]), ['status' => 'a_refaire', 'review_note' => 'Illisible'])->assertOk()
            ->assertJson(['status' => 'a_refaire', 'note' => 'Illisible']);
    }

    public function test_documents_are_sent_by_email_with_a_signed_download_link(): void
    {
        Mail::fake();
        $space = $this->space();
        $this->unlock($space);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [$this->pdf()]]);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->partner->id, 'type' => 'rapport', 'files' => [$this->pdf('rapport.pdf')]]);
        $pi = $this->user(User::ROLE_PI);
        $page = route('document-spaces.show', $space);

        // Choix des documents à envoyer : les deux, factures seulement, rapports seulement (un de chaque ici).
        $this->actingAs($pi)->get($page)->assertOk()->assertSee('Envoyer par e-mail')
            ->assertSee('Factures et rapports')->assertSee('Factures seulement')->assertSee('Rapports seulement')
            ->assertSee('name="type" id="mail-type-facture" value="facture"', false)
            ->assertSee('data-subject="Factures · '.$space->name.'"', false);
        // Adresse invalide : rien n'est envoyé.
        $this->actingAs($pi)->from($page)->post(route('document-spaces.email', $space), ['recipients' => 'compta@exemple.org, pas-une-adresse', 'subject' => 'Factures'])
            ->assertSessionHasErrors('recipients');
        Mail::assertNothingSent();

        // Factures seulement (filtre), deux destinataires.
        $this->actingAs($pi)->from($page)->post(route('document-spaces.email', $space), [
            'recipients' => "compta@exemple.org;\nCoordination@Exemple.org", 'subject' => 'Factures novembre', 'message' => 'Bonjour', 'type' => 'facture',
        ])->assertRedirect($page);

        $sent = null;
        Mail::assertSent(AgentDocumentsMail::class, function (AgentDocumentsMail $mail) use (&$sent) {
            $sent = $mail;

            return $mail->hasTo('compta@exemple.org') && $mail->hasTo('coordination@exemple.org') && $mail->documents->count() === 1;
        });
        $this->assertTrue($sent->attachFiles);
        $this->assertCount(1, $sent->attachments());
        // Factures seulement : titre et récapitulatif sans colonne des rapports.
        $sent->assertSeeInHtml('Factures')->assertDontSeeInHtml('Factures et rapports')->assertDontSeeInHtml('Rapport d&#039;activité', false)
            ->assertSeeInHtml('Akinlabi Rachidi (27)')->assertDontSeeInHtml('Alagbe');
        $this->actingAs($pi)->get($page)->assertSee('1 facture(s)');
        $this->assertSame('documents.envoi_mail', AuditLog::latest('id')->value('action'));
        $this->actingAs($pi)->get($page)->assertSee('compta@exemple.org, coordination@exemple.org');
        auth()->logout();

        // Lien signé : ZIP sans compte ; lien modifié ou expiré : refusé.
        $this->get($sent->link)->assertOk()->assertDownload();
        $this->get(str_replace('type=facture', 'type=rapport', $sent->link))->assertForbidden();
        $this->travel(8)->days();
        $this->get($sent->link)->assertForbidden();
    }

    public function test_documents_can_be_sent_from_another_mailbox_of_the_organisation(): void
    {
        Mail::fake();
        config(['services.ms_graph.sender' => 'noreply@airid-africa.com', 'services.ms_graph.sender_domains' => null]);
        $space = $this->space();
        $this->unlock($space);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [$this->pdf()]]);
        $pi = $this->user(User::ROLE_PI, ['email' => 'Coordination@airid-africa.com', 'name' => 'Coordination']);
        $page = route('document-spaces.show', $space);
        $this->actingAs($pi)->get($page)->assertSee('id="sender-moi"', false)->assertSee('@airid-africa.com');
        $send = fn (array $sender) => $this->actingAs($pi)->from($page)->post(route('document-spaces.email', $space), ['recipients' => 'compta@exemple.org', 'subject' => 'Factures'] + $sender);

        // Adresse hors de l'organisation : refusée.
        $send(['sender' => 'autre', 'sender_email' => 'quelquun@gmail.com'])->assertSessionHasErrors('sender_email');
        Mail::assertNothingSent();

        // Sa propre adresse, puis une autre boîte de l'organisation.
        $send(['sender' => 'moi'])->assertSessionHasNoErrors();
        Mail::assertSent(AgentDocumentsMail::class, fn (AgentDocumentsMail $mail) => $mail->hasFrom('coordination@airid-africa.com', 'Coordination'));
        $send(['sender' => 'autre', 'sender_email' => 'Finances@AIRID-africa.com'])->assertSessionHasNoErrors();
        Mail::assertSent(AgentDocumentsMail::class, fn (AgentDocumentsMail $mail) => $mail->fromAddress === 'finances@airid-africa.com');
        $this->actingAs($pi)->get($page)->assertSee('(depuis finances@airid-africa.com)');
    }

    public function test_graph_sends_from_the_requested_mailbox_of_an_allowed_domain_only(): void
    {
        config(['services.ms_graph' => ['tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'sender' => 'noreply@airid-africa.com', 'sender_name' => 'No Reply AIRID', 'sender_domains' => null]]);
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'jeton', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(null, 202),
        ]);
        $transport = GraphTransport::fromConfig();
        $mail = function (?string $mailbox) {
            $email = (new Email)->from(new Address($mailbox ?? 'noreply@airid-africa.com', 'Coordination'))
                ->to('compta@exemple.org')->subject('Factures')->text('Bonjour');
            if ($mailbox) {
                $email->getHeaders()->addTextHeader(GraphTransport::SENDER_HEADER, $mailbox);
            }

            return $email;
        };

        $transport->send($mail('coordination@airid-africa.com'));
        $transport->send($mail('pirate@exemple.org'));
        $transport->send($mail(null));

        $posts = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_contains($r->url(), 'sendMail'))->values();
        $this->assertStringContainsString('/users/coordination%40airid-africa.com/sendMail', $posts[0]->url());
        $this->assertSame('coordination@airid-africa.com', $posts[0]['message']['from']['emailAddress']['address']);
        $this->assertSame('Coordination', $posts[0]['message']['from']['emailAddress']['name']);
        // Domaine non autorisé, ou aucune demande : boîte par défaut.
        $this->assertStringContainsString('/users/noreply%40airid-africa.com/sendMail', $posts[1]->url());
        $this->assertSame('No Reply AIRID', $posts[2]['message']['from']['emailAddress']['name']);
    }

    public function test_heavy_selection_is_sent_as_a_link_only(): void
    {
        Mail::fake();
        $space = $this->space();
        $this->unlock($space);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [$this->pdf('lourde.pdf')]])
            ->assertSessionHasNoErrors();
        // Taille fixée en base : un vrai fichier de 3 Mo dépasserait upload_max_filesize (2 Mo par défaut, en CI).
        AgentDocument::query()->update(['size' => 3_000_000]);

        $this->actingAs($this->user(User::ROLE_PI))->post(route('document-spaces.email', $space), ['recipients' => 'compta@exemple.org', 'subject' => 'Factures']);
        Mail::assertSent(AgentDocumentsMail::class, fn (AgentDocumentsMail $mail) => ! $mail->attachFiles && $mail->attachments() === []);
    }

    public function test_documents_are_not_downloadable_without_manager_rights(): void
    {
        $space = $this->space();
        $this->unlock($space);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [$this->pdf()]]);
        $document = AgentDocument::firstOrFail();

        $this->get(route('document-spaces.file', [$space, $document]))->assertRedirect(route('login'));
        $team = $this->user(User::ROLE_TEAM, ['team_id' => $this->team->id]);
        $this->actingAs($team)->get(route('document-spaces.file', [$space, $document]))->assertRedirect();
        $this->actingAs($this->user(User::ROLE_PI))->get(route('document-spaces.file', [$space, $document]))->assertOk();
    }

    public function test_manager_tracks_reviews_and_downloads(): void
    {
        $space = $this->space();
        $this->unlock($space);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'facture', 'files' => [$this->pdf()]]);
        $this->post(route('documents.public.upload', $space->token), ['collector_id' => $this->agent->id, 'type' => 'rapport', 'files' => [$this->pdf('rapport.pdf')]]);
        [$invoice, $report] = AgentDocument::orderBy('id')->get()->all();

        $pi = $this->user(User::ROLE_PI);
        // Suivi : dossier complet pour l'agent 27, manquant pour son binôme.
        $this->actingAs($pi)->get(route('document-spaces.show', $space))->assertOk()
            ->assertSee('1 / 2 avec facture et rapport')->assertSee('Manquant');
        $this->actingAs($pi)->get(route('document-spaces.show', [$space, 'incomplets' => 1]))->assertOk()
            ->assertSee('Alagbe Kafayath');

        // Validation ; correction demandée avec motif obligatoire.
        $this->actingAs($pi)->put(route('document-spaces.review', [$space, $invoice]), ['status' => 'valide'])->assertRedirect();
        $this->assertSame([AgentDocument::STATUS_VALID, $pi->id], [$invoice->refresh()->status, $invoice->reviewed_by]);
        $this->actingAs($pi)->put(route('document-spaces.review', [$space, $report]), ['status' => 'a_refaire'])->assertSessionHasErrors('review_note');
        $this->actingAs($pi)->put(route('document-spaces.review', [$space, $report]), ['status' => 'a_refaire', 'review_note' => 'Signature manquante'])->assertRedirect();
        auth()->logout();

        // L'agent voit le motif sur son appareil.
        $this->get(route('documents.public.show', $space->token))->assertSee('À corriger : Signature manquante');

        $this->actingAs($pi)->get(route('document-spaces.download', $space))->assertOk()->assertDownload();
        $this->actingAs($pi)->get(route('document-spaces.download', [$space, 'type' => 'facture', 'status' => 'a_refaire']))->assertRedirect();

        $this->actingAs($pi)->delete(route('document-spaces.documents.destroy', [$space, $report]))->assertRedirect();
        Storage::disk('local')->assertMissing($report->path);
        $this->assertSame(1, AgentDocument::count());
    }

    public function test_team_account_opens_without_pin_and_only_sees_its_agents(): void
    {
        $other = Team::create(['code' => '33-43', 'name' => 'Autre', 'health_zone_id' => $this->team->health_zone_id]);
        $stranger = Collector::create(['code' => '33', 'name' => 'Zinsou Paul', 'team_id' => $other->id, 'health_zone_id' => $this->team->health_zone_id, 'is_active' => true]);
        $account = $this->user(User::ROLE_TEAM, ['team_id' => $this->team->id]);

        $this->actingAs($account)->get(route('team.documents'))->assertRedirect(route('team.space'))->assertSessionHas('info');

        $space = $this->space();
        $this->actingAs($account)->get(route('team.documents'))->assertRedirect($space->publicUrl());
        $this->actingAs($account)->get($space->publicUrl())->assertOk()
            ->assertSee('Akinlabi Rachidi')->assertSee('Alagbe Kafayath')->assertDontSee('Zinsou Paul');
        // Agent d'un autre binôme refusé.
        $this->actingAs($account)->post(route('documents.public.upload', $space->token), ['collector_id' => $stranger->id, 'type' => 'facture', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('collector_id');
    }

    public function test_closing_the_space_or_renewing_the_pin_locks_it(): void
    {
        $space = $this->space();
        $pi = $this->user(User::ROLE_PI);
        $this->unlock($space);
        $this->get(route('documents.public.show', $space->token))->assertSee('Déposer mes documents');

        $this->actingAs($pi)->post(route('document-spaces.regenerate', $space), ['what' => 'pin'])->assertRedirect();
        auth()->logout();
        $this->get(route('documents.public.show', $space->token))->assertSee('Code PIN de l\'espace', false);

        $this->actingAs($pi)->put(route('document-spaces.update', $space), ['name' => $space->name, 'linked_to_survey' => '1'])->assertRedirect();
        auth()->logout();
        $this->assertFalse($space->refresh()->active);
        $this->get(route('documents.public.show', $space->token))->assertNotFound();
    }
}
