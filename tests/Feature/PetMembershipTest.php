<?php

namespace Tests\Feature;

use App\Enums\DoctorType;
use App\Enums\ServiceCategory;
use App\Livewire\Coupons\CouponsPage;
use App\Livewire\Doctors\DoctorServicesModal;
use App\Livewire\Doctors\DoctorsPage;
use App\Livewire\Mobile\User\ScheduleConfirmationPage;
use App\Livewire\Mobile\User\SchedulePage;
use App\Livewire\Plans\PlanBenefitsModal;
use App\Livewire\Plans\PlanCoverageModal;
use App\Livewire\Plans\PlansPage;
use App\Livewire\Policies\PetPolicyPage;
use App\Livewire\Policies\PolicyPreregistrationsPage;
use App\Livewire\Services\ServicesPage;
use App\Models\Appointment;
use App\Models\Coupon;
use App\Models\Doctor;
use App\Models\DoctorService;
use App\Models\Office;
use App\Models\Plan;
use App\Models\PlanBenefit;
use App\Models\PlanCoverage;
use App\Models\Policy;
use App\Models\PolicyService;
use App\Models\Service;
use App\Models\Specialty;
use App\Models\User;
use App\Services\Auth\PolicyPreregistrationService;
use App\Services\Policies\GroupPolicyCapacityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class PetMembershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_services_can_be_classified_and_coupons_cannot_mix_categories(): void
    {
        $admin = User::factory()->create(['profile' => 'Admin']);
        $this->actingAs($admin);

        Livewire::test(ServicesPage::class)
            ->set('form.name', 'Consulta Veterinaria')
            ->set('form.type', 'Event')
            ->set('form.category', 'Pet')
            ->set('form.price', 300)
            ->set('form.cost', 200)
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(ServicesPage::class)
            ->set('form.name', 'Consulta General')
            ->set('form.type', 'Event')
            ->set('form.category', 'Standard')
            ->set('form.price', 400)
            ->set('form.cost', 250)
            ->call('save')
            ->assertHasNoErrors();

        $petService = Service::where('name', 'Consulta Veterinaria')->firstOrFail();
        $standardService = Service::where('name', 'Consulta General')->firstOrFail();

        $this->assertSame(ServiceCategory::Pet, $petService->category);
        $this->assertSame(ServiceCategory::Standard, $standardService->category);

        Livewire::test(CouponsPage::class)
            ->set('form.name', 'Cupón Mixto Inválido')
            ->set('form.type', 'Amount')
            ->set('form.services', [(string) $petService->id, (string) $standardService->id])
            ->set('form.value', '200')
            ->set('form.min', '0')
            ->set('form.max', '500')
            ->set('form.inmax_coverage_percent', '50')
            ->call('save')
            ->assertHasErrors(['form.services']);
    }

    public function test_pet_doctors_are_treated_as_providers_and_only_accept_pet_services(): void
    {
        $admin = User::factory()->create(['profile' => 'Admin']);
        $this->actingAs($admin);

        $petService = Service::create([
            'name' => 'Vacuna Antirrábica',
            'type' => 'Event',
            'category' => 'Pet',
            'price' => 250,
            'cost' => 150,
        ]);

        $standardService = Service::create([
            'name' => 'Química Sanguínea',
            'type' => 'Event',
            'category' => 'Standard',
            'price' => 500,
            'cost' => 300,
        ]);

        $specialty = Specialty::create([
            'name' => 'Veterinaria General',
            'service_id' => $petService->id,
        ]);

        // Create Pet doctor without license or university (treated as provider)
        Livewire::test(DoctorsPage::class)
            ->set('form.type', DoctorType::Pet->value)
            ->set('form.name', 'Clínica Huellitas')
            ->set('form.business_name', 'Huellitas Vet')
            ->set('form.email', 'vet@huellitas.mx')
            ->set('form.phone', '3311223344')
            ->set('form.specialty', (string) $specialty->id)
            ->set('form.license', '')
            ->set('form.university', '')
            ->set('form.address', 'Av. Vallarta 1000')
            ->set('form.maps_url', 'https://maps.example.com/vet')
            ->set('form.discount', 10)
            ->set('form.commission', 5)
            ->call('save')
            ->assertHasNoErrors();

        $petDoctor = Doctor::where('business_name', 'Huellitas Vet')->firstOrFail();
        $this->assertSame(DoctorType::Pet, $petDoctor->type);
        $this->assertTrue($petDoctor->type->isProviderLike());

        $standardDoctorUser = User::factory()->create(['profile' => 'Doctor', 'phone' => '3399887766']);
        $standardDoctor = Doctor::create([
            'user_id' => $standardDoctorUser->id,
            'specialty_id' => $specialty->id,
            'type' => DoctorType::Doctor->value,
            'license' => 'CED12345',
            'university' => 'UDG',
            'address' => 'Calle 1',
            'maps_url' => 'https://maps.example.com/doc',
        ]);

        // Pet doctor modal lists only Pet services and rejects Standard service
        $petModal = Livewire::test(DoctorServicesModal::class)
            ->call('editServices', $petDoctor->id);

        $availableForPetIds = collect($petModal->get('services'))->pluck('id')->all();
        $this->assertContains($petService->id, $availableForPetIds);
        $this->assertNotContains($standardService->id, $availableForPetIds);

        $petModal
            ->set('serviceId', $standardService->id)
            ->call('addService')
            ->assertHasErrors(['serviceId']);

        $petModal
            ->set('serviceId', $petService->id)
            ->call('addService')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('doctor_services', [
            'doctor_id' => $petDoctor->id,
            'service_id' => $petService->id,
        ]);

        // Standard doctor modal lists only Standard services and rejects Pet service
        $standardModal = Livewire::test(DoctorServicesModal::class)
            ->call('editServices', $standardDoctor->id);

        $availableForStandardIds = collect($standardModal->get('services'))->pluck('id')->all();
        $this->assertContains($standardService->id, $availableForStandardIds);
        $this->assertNotContains($petService->id, $availableForStandardIds);

        $standardModal
            ->set('serviceId', $petService->id)
            ->call('addService')
            ->assertHasErrors(['serviceId']);
    }

    public function test_plans_filter_coverage_and_benefits_by_membership_type(): void
    {
        $admin = User::factory()->create(['profile' => 'Admin']);
        $this->actingAs($admin);

        Livewire::test(PlansPage::class)
            ->set('form.name', 'Plan Mascotas Plus')
            ->set('form.price', '899.00')
            ->set('form.type', 'Pet')
            ->call('save')
            ->assertHasNoErrors();

        $petPlan = Plan::where('name', 'Plan Mascotas Plus')->firstOrFail();
        $individualPlan = Plan::create([
            'name' => 'Plan Individual Humano',
            'price' => 1299.00,
            'type' => 'Individual',
            'status' => 'Active',
        ]);

        $petService = Service::create([
            'name' => 'Desparasitación',
            'type' => 'Event',
            'category' => 'Pet',
            'price' => 200,
            'cost' => 100,
        ]);

        $standardService = Service::create([
            'name' => 'Consulta Dental',
            'type' => 'Event',
            'category' => 'Standard',
            'price' => 400,
            'cost' => 200,
        ]);

        $petCoupon = Coupon::create([
            'service_id' => $petService->id,
            'name' => 'Cupón Estética Canina',
            'type' => 'Percentage',
            'value' => 20,
            'limit_min' => 0,
            'limit_max' => 0,
            'inmax_coverage_percent' => 50,
        ]);
        $petCoupon->services()->sync([$petService->id]);

        $standardCoupon = Coupon::create([
            'service_id' => $standardService->id,
            'name' => 'Cupón Limpieza Dental',
            'type' => 'Percentage',
            'value' => 30,
            'limit_min' => 0,
            'limit_max' => 0,
            'inmax_coverage_percent' => 50,
        ]);
        $standardCoupon->services()->sync([$standardService->id]);

        // Coverage filtering for Pet Plan
        $coverageModal = Livewire::test(PlanCoverageModal::class)
            ->call('editCoverage', $petPlan->id);

        $petPlanServiceIds = collect($coverageModal->get('services'))->pluck('id')->all();
        $this->assertContains($petService->id, $petPlanServiceIds);
        $this->assertNotContains($standardService->id, $petPlanServiceIds);

        $coverageModal
            ->set('serviceId', $standardService->id)
            ->call('addCoverage')
            ->assertHasErrors(['serviceId']);

        $coverageModal
            ->set('serviceId', $petService->id)
            ->call('addCoverage')
            ->assertHasNoErrors();

        // Benefits filtering for Pet Plan
        $benefitsModal = Livewire::test(PlanBenefitsModal::class)
            ->call('editBenefits', $petPlan->id);

        $petPlanCouponIds = collect($benefitsModal->get('availableCoupons'))->pluck('id')->all();
        $this->assertContains($petCoupon->id, $petPlanCouponIds);
        $this->assertNotContains($standardCoupon->id, $petPlanCouponIds);

        $benefitsModal
            ->set('selectedBenefitId', $standardCoupon->id)
            ->call('addBenefit')
            ->assertHasErrors(['selectedBenefitId']);

        $benefitsModal
            ->set('selectedBenefitId', $petCoupon->id)
            ->call('addBenefit')
            ->assertHasNoErrors();

        // Individual Plan excludes Pet services & Pet coupons
        $humanCoverageModal = Livewire::test(PlanCoverageModal::class)
            ->call('editCoverage', $individualPlan->id);
        $this->assertNotContains($petService->id, collect($humanCoverageModal->get('services'))->pluck('id')->all());

        $humanBenefitsModal = Livewire::test(PlanBenefitsModal::class)
            ->call('editBenefits', $individualPlan->id);
        $this->assertNotContains($petCoupon->id, collect($humanBenefitsModal->get('availableCoupons'))->pluck('id')->all());
    }

    public function test_pet_policy_creation_requires_root_parent_generates_suffixes_and_excludes_preregistration(): void
    {
        $admin = User::factory()->create(['profile' => 'Admin']);
        $sales = User::factory()->create(['profile' => 'Sales']);
        $this->actingAs($admin);

        $owner = User::factory()->create([
            'name' => 'Juan Pérez',
            'profile' => 'User',
            'email' => 'juan@correo.com',
            'contact_email' => 'juan@correo.com',
            'phone' => '3312345678-01',
            'pin' => '1234',
            'pin_set_at' => now(),
        ]);

        $individualPlan = Plan::create([
            'name' => 'Plan Individual',
            'price' => 999,
            'type' => 'Individual',
            'status' => 'Active',
        ]);

        $rootPolicy = Policy::create([
            'user_id' => $owner->id,
            'sales_user_id' => $sales->id,
            'plan_id' => $individualPlan->id,
            'number' => 'INX26IN01-00001',
            'type' => 'Individual',
            'status' => 'Active',
        ]);

        $dependentUser = User::factory()->create([
            'profile' => 'User',
            'phone' => '3312345678-02',
        ]);
        $childMemberPolicy = Policy::create([
            'user_id' => $dependentUser->id,
            'plan_id' => $individualPlan->id,
            'parent_policy_id' => $rootPolicy->id,
            'number' => 'INX26IN01-00001-01',
            'type' => 'Individual',
            'status' => 'Active',
        ]);

        $petService = Service::create([
            'name' => 'Consulta Veterinaria',
            'type' => 'Event',
            'category' => 'Pet',
            'price' => 300,
            'cost' => 150,
        ]);

        $petPlan = Plan::create([
            'name' => 'Plan Mascotas Básico',
            'price' => 499,
            'type' => 'Pet',
            'status' => 'Active',
        ]);

        PlanCoverage::create([
            'plan_id' => $petPlan->id,
            'service_id' => $petService->id,
            'events' => 4,
        ]);

        // Non-root policy must be rejected as parent_policy
        Livewire::test(PetPolicyPage::class)
            ->set('form.name', 'Firulais')
            ->set('form.pet_race', 'Perro Pastor Alemán')
            ->set('form.parent_policy', (string) $childMemberPolicy->id)
            ->set('form.plan', (string) $petPlan->id)
            ->call('save')
            ->assertHasErrors(['form.parent_policy']);

        // Root policy succeeds with free-text race, dummy email, phone suffix -03, and policy suffix -02
        Livewire::test(PetPolicyPage::class)
            ->set('form.name', 'Firulais')
            ->set('form.pet_race', 'Perro Pastor Alemán')
            ->set('form.parent_policy', (string) $rootPolicy->id)
            ->set('form.plan', (string) $petPlan->id)
            ->set('form.sales_user', (string) $sales->id)
            ->call('save')
            ->assertHasNoErrors();

        $petPolicy = Policy::where('type', 'Pet')->with('user')->firstOrFail();
        $this->assertSame($rootPolicy->id, $petPolicy->parent_policy_id);
        $this->assertSame('INX26IN01-00001-02', $petPolicy->number);
        $this->assertSame('3312345678-03', $petPolicy->user->phone);
        $this->assertSame('Perro Pastor Alemán', $petPolicy->user->pet_race);
        $this->assertStringEndsWith('@pets.inmax.local', $petPolicy->user->email);
        $this->assertTrue($petPolicy->user->is_pet);
        $this->assertFalse($petPolicy->user->is_dependent);

        $this->assertDatabaseHas('policy_services', [
            'policy_id' => $petPolicy->id,
            'service_id' => $petService->id,
            'included' => 4,
        ]);

        // Verify Group policy capacity ignores Pet child policies
        $groupPlan = Plan::create([
            'name' => 'Plan Colectivo',
            'price' => 5000,
            'type' => 'Group',
            'status' => 'Active',
        ]);
        $groupOwner = User::factory()->create(['profile' => 'User', 'phone' => '3355556666-01']);
        $groupPolicy = Policy::create([
            'user_id' => $groupOwner->id,
            'plan_id' => $groupPlan->id,
            'number' => 'INX26GR02-00001',
            'type' => 'Group',
            'members' => 3,
            'status' => 'Active',
        ]);

        Livewire::test(PetPolicyPage::class)
            ->set('form.name', 'Michi')
            ->set('form.pet_race', 'Gato Siamés')
            ->set('form.parent_policy', (string) $groupPolicy->id)
            ->set('form.plan', (string) $petPlan->id)
            ->call('save')
            ->assertHasNoErrors();

        $groupPetPolicy = Policy::where('parent_policy_id', $groupPolicy->id)->where('type', 'Pet')->firstOrFail();
        $groupPetPolicy->update(['status' => 'Active']);

        $capacity = app(GroupPolicyCapacityService::class)->summary($groupPolicy);
        $this->assertSame(1, $capacity['registered_members']);
        $this->assertSame(2, $capacity['available_slots']);

        // Verify Pet plans do not appear in Preregistrations and cannot be used for preregistration
        $preregPage = Livewire::test(PolicyPreregistrationsPage::class);
        $this->assertNotContains($petPlan->id, $preregPage->get('preregistrationPlans')->pluck('id')->all());
        $this->assertNotContains($petPlan->id, $preregPage->get('preregistrationGroupPlans')->pluck('id')->all());
        $this->assertNotContains($petPlan->id, $preregPage->get('preregistrationFilterPlans')->pluck('id')->all());

        $this->expectException(InvalidArgumentException::class);
        app(PolicyPreregistrationService::class)->createInvitation(
            salesUser: $sales,
            phone: '3377778888',
            planId: $petPlan->id,
            deliverWhatsApp: false,
        );
    }

    public function test_parent_login_shows_pet_profile_and_pet_mobile_home_displays_only_allowed_actions(): void
    {
        $owner = User::factory()->create([
            'name' => 'María López',
            'profile' => 'User',
            'phone' => '3344556677-01',
            'pin' => '4321',
            'pin_set_at' => now(),
        ]);

        $individualPlan = Plan::create([
            'name' => 'Plan Individual',
            'price' => 999,
            'type' => 'Individual',
            'status' => 'Active',
        ]);

        $parentPolicy = Policy::create([
            'user_id' => $owner->id,
            'plan_id' => $individualPlan->id,
            'number' => 'INX26IN01-00010',
            'type' => 'Individual',
            'status' => 'Active',
            'start_date' => now()->subDay(),
            'end_date' => now()->addYear(),
        ]);

        $petPlan = Plan::create([
            'name' => 'Plan Mascotas',
            'price' => 499,
            'type' => 'Pet',
            'status' => 'Active',
        ]);

        $petUser = User::factory()->create([
            'name' => 'Luna',
            'profile' => 'User',
            'email' => 'pet.3344556677.02@pets.inmax.local',
            'phone' => '3344556677-02',
            'pet_race' => 'Gata Persa',
            'pin' => '4321',
            'pin_set_at' => now(),
        ]);

        $petPolicy = Policy::create([
            'user_id' => $petUser->id,
            'plan_id' => $petPlan->id,
            'parent_policy_id' => $parentPolicy->id,
            'number' => 'INX26IN01-00010-01',
            'type' => 'Pet',
            'status' => 'Active',
            'start_date' => now()->subDay(),
            'end_date' => now()->addYear(),
        ]);

        PolicyService::create([
            'policy_id' => $petPolicy->id,
            'included' => 3,
            'used' => 1,
        ]);

        // 1. Login with parent 10-digit phone + PIN -> redirects to profile selection
        $this->startSession();
        $loginResponse = $this->post('/login', [
            '_token' => csrf_token(),
            'phone' => '3344556677',
            'password' => '4321',
        ]);

        $loginResponse->assertRedirect(route('login.profiles'));

        // 2. Profile selection page displays both owner and pet with Mascota label
        $profilesResponse = $this->get(route('login.profiles'));
        $profilesResponse->assertOk();
        $profilesResponse->assertSee('María López');
        $profilesResponse->assertSee('Luna');
        $profilesResponse->assertSee('Mascota · Gata Persa');

        // 3. Selecting the pet profile authenticates as the pet and redirects to /user/home
        $selectResponse = $this->get(route('login.profiles.select', $petUser->id));
        $selectResponse->assertRedirect('/user/home');
        $this->assertAuthenticatedAs($petUser);

        // 4. Pet mobile home shows ONLY Programar consulta and Mi uso de membresía
        $homeResponse = $this->get(route('user.home'));
        $homeResponse->assertOk();
        $homeResponse->assertSee('Programar consulta');
        $homeResponse->assertSee('Mi uso de membresía');
        $homeResponse->assertDontSee('Solicitar ambulancia');
        $homeResponse->assertDontSee('Mis consultas y servicios');
        $homeResponse->assertDontSee('Mi historial médico');
        $homeResponse->assertDontSee('Whatsapp');

        // 5. Pet status page renders cleanly with Mascotas type
        $statusResponse = $this->get(route('user.status'));
        $statusResponse->assertOk();

        // 6. Switching profile via "Cambiar perfil" (under auth:sanctum + AuthenticateSession) works without error or logout
        $this->get(route('user.profiles'))
            ->assertOk()
            ->assertSee('María López')
            ->assertSee('Luna');

        $switchToOwner = $this->get(route('user.profiles.select', $owner->id));
        $switchToOwner->assertRedirect(route('user.home'));
        $this->assertAuthenticatedAs($owner, 'web');

        $this->get(route('user.home'))
            ->assertOk()
            ->assertSee('María López');
    }

    public function test_pet_mobile_schedule_hides_offices_selects_veterinarian_and_filters_offered_services(): void
    {
        $office = Office::create([
            'name' => 'Consultorio Central INMAX',
            'address' => 'Av. Patria 500',
            'maps_url' => 'https://maps.example.com/office',
            'phone_number' => '3310000000',
        ]);

        $petServiceA = Service::create([
            'name' => 'Consulta General Veterinaria',
            'type' => 'Event',
            'category' => 'Pet',
            'price' => 350,
            'cost' => 200,
        ]);

        $petServiceB = Service::create([
            'name' => 'Vacuna Séxtuple',
            'type' => 'Event',
            'category' => 'Pet',
            'price' => 450,
            'cost' => 250,
        ]);

        $petServiceOtherVet = Service::create([
            'name' => 'Profilaxis Dental Canina',
            'type' => 'Event',
            'category' => 'Pet',
            'price' => 900,
            'cost' => 500,
        ]);

        $vetSpecialty = Specialty::create([
            'name' => 'Medicina Veterinaria',
            'service_id' => $petServiceA->id,
        ]);

        $vetUser1 = User::factory()->create([
            'name' => 'Dra. Sofía Veterinaria',
            'profile' => 'Doctor',
            'phone' => '3311112222',
        ]);
        $vet1 = Doctor::create([
            'user_id' => $vetUser1->id,
            'specialty_id' => $vetSpecialty->id,
            'type' => DoctorType::Pet->value,
            'business_name' => 'Vet Sofía',
            'license' => '',
            'university' => '',
            'address' => 'Av. México 1234',
            'maps_url' => 'https://maps.example.com/vet1',
        ]);
        DoctorService::create(['doctor_id' => $vet1->id, 'service_id' => $petServiceA->id]);
        DoctorService::create(['doctor_id' => $vet1->id, 'service_id' => $petServiceB->id]);

        $vetUser2 = User::factory()->create([
            'name' => 'Clínica Patitas Felices',
            'profile' => 'Doctor',
            'phone' => '3322223333',
        ]);
        $vet2 = Doctor::create([
            'user_id' => $vetUser2->id,
            'specialty_id' => $vetSpecialty->id,
            'type' => DoctorType::Pet->value,
            'business_name' => 'Patitas Felices',
            'license' => '',
            'university' => '',
            'address' => 'Av. Américas 800',
            'maps_url' => 'https://maps.example.com/vet2',
        ]);
        DoctorService::create(['doctor_id' => $vet2->id, 'service_id' => $petServiceOtherVet->id]);

        $humanDocUser = User::factory()->create([
            'name' => 'Dr. Roberto Médico',
            'profile' => 'Doctor',
            'phone' => '3333334444',
        ]);
        $humanDoc = Doctor::create([
            'user_id' => $humanDocUser->id,
            'specialty_id' => $vetSpecialty->id,
            'type' => DoctorType::Doctor->value,
            'license' => 'CED998877',
            'university' => 'UDG',
            'address' => 'Calle Salud 10',
            'maps_url' => 'https://maps.example.com/humandoc',
        ]);

        $owner = User::factory()->create([
            'name' => 'Carlos Ruiz',
            'profile' => 'User',
            'phone' => '3388889999-01',
        ]);
        $humanPlan = Plan::create([
            'name' => 'Plan Individual',
            'price' => 999,
            'type' => 'Individual',
            'status' => 'Active',
        ]);
        $parentPolicy = Policy::create([
            'user_id' => $owner->id,
            'plan_id' => $humanPlan->id,
            'number' => 'INX26IN01-00099',
            'type' => 'Individual',
            'status' => 'Active',
            'start_date' => now()->subDay(),
            'end_date' => now()->addYear(),
        ]);

        $petPlan = Plan::create([
            'name' => 'Plan Mascotas',
            'price' => 499,
            'type' => 'Pet',
            'status' => 'Active',
        ]);
        $petUser = User::factory()->create([
            'name' => 'Rocky',
            'profile' => 'User',
            'email' => 'pet.3388889999.02@pets.inmax.local',
            'phone' => '3388889999-02',
            'pet_race' => 'Beagle',
        ]);
        $petPolicy = Policy::create([
            'user_id' => $petUser->id,
            'plan_id' => $petPlan->id,
            'parent_policy_id' => $parentPolicy->id,
            'number' => 'INX26IN01-00099-01',
            'type' => 'Pet',
            'status' => 'Active',
            'start_date' => now()->subDay(),
            'end_date' => now()->addYear(),
        ]);

        PolicyService::create([
            'policy_id' => $petPolicy->id,
            'service_id' => $petServiceA->id,
            'included' => 2,
            'used' => 0,
        ]);

        // Standard owner still sees offices (Consultorio)
        $this->actingAs($owner);
        $this->get(route('user.schedule'))
            ->assertOk()
            ->assertSee('Consultorio')
            ->assertSee($office->name);

        // Pet user does NOT see offices, sees veterinarians only
        $this->actingAs($petUser);
        $petScheduleResponse = $this->get(route('user.schedule'));
        $petScheduleResponse->assertOk();
        $petScheduleResponse->assertDontSee('Consultorio Central INMAX');
        $petScheduleResponse->assertSee('Veterinario');
        $petScheduleResponse->assertSee('Dra. Sofía Veterinaria');
        $petScheduleResponse->assertSee('Clínica Patitas Felices');
        $petScheduleResponse->assertDontSee('Dr. Roberto Médico');

        $component = Livewire::test(SchedulePage::class);

        // Selecting vet 1 filters services to only vet 1's services and sets 1-hour slots from 09:00 to 18:00
        $component->set('selectedDoctor', $vet1->id);
        $vet1ServiceIds = $component->get('services')->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$petServiceA->id, $petServiceB->id], $vet1ServiceIds);
        $this->assertNotContains($petServiceOtherVet->id, $vet1ServiceIds);

        $availableHourIds = collect($component->get('availableHours'))->pluck('id')->all();
        $this->assertSame(
            ['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00'],
            $availableHourIds
        );

        // Switching to vet 2 resets selectedServices and shows only vet 2's services
        $component->set('selectedServices', [$petServiceA->id]);
        $component->set('selectedDoctor', $vet2->id);
        $this->assertSame([], $component->get('selectedServices'));
        $this->assertSame([$petServiceOtherVet->id], $component->get('services')->pluck('id')->all());

        // Rejects booking a service not offered by vet 2
        $component
            ->set('selectedServices', [$petServiceA->id])
            ->call('schedule')
            ->assertHasErrors(['selectedServices.0']);

        // Valid booking with vet 1 and its offered service creates appointment without office_id
        $component
            ->set('selectedDoctor', $vet1->id)
            ->set('selectedServices', [$petServiceA->id, $petServiceB->id])
            ->call('schedule')
            ->assertHasNoErrors()
            ->assertRedirect(ScheduleConfirmationPage::class);

        $appointment = Appointment::where('user_id', $petUser->id)->latest('id')->firstOrFail();
        $this->assertSame($vet1->id, $appointment->doctor_id);
        $this->assertNull($appointment->office_id);
        $this->assertEqualsCanonicalizing(
            [$petServiceA->id, $petServiceB->id],
            $appointment->services()->pluck('service_id')->all()
        );

        // Confirmation page renders veterinarian, services, and vet address cleanly
        session()->put('appointment_confirmation_id', $appointment->id);
        $this->get(route('user.schedule-confirmation'))
            ->assertOk()
            ->assertSee('Dra. Sofía Veterinaria')
            ->assertSee('Consulta General Veterinaria')
            ->assertSee('Av. México 1234')
            ->assertDontSee('Consultorio :');
    }
}
