<?php

namespace Tests\Feature;

use App\Filament\Resources\HomeDeals\HomeDealResource;
use App\Filament\Resources\HomeDeals\Pages\CreateHomeDeal;
use App\Filament\Resources\HomeDeals\Pages\EditHomeDeal;
use App\Models\Department;
use App\Models\HomeDeal;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class HomeDealsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Storage::fake('fleet_assets');
    }

    private function staff(string $department = 'customer-support'): User
    {
        return User::factory()->create(['department_id' => Department::where('slug', $department)->value('id')]);
    }

    public function test_the_home_page_starts_with_the_three_deals_it_had(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSeeInOrder(['Lagos - Heathrow', 'Lagos - Germany', 'Moroccan House Marrakech, MA'])
            ->assertSee(asset('assets/figma/landing/deal-heathrow.png'), false)
            ->assertSee('2,576,920');
    }

    public function test_hidden_and_ended_deals_leave_the_home_page(): void
    {
        HomeDeal::where('title', 'Lagos - Heathrow')->update(['is_active' => false]);
        HomeDeal::where('title', 'Lagos - Germany')->update(['ends_on' => today()->subDay()]);
        HomeDeal::create(['kind' => 'Holiday', 'title' => 'Zanzibar Escape', 'image' => 'deals/z.jpg', 'ends_on' => today(), 'link' => '/air']);

        $this->get(route('home'))
            ->assertDontSee('Lagos - Heathrow')
            ->assertDontSee('Lagos - Germany')
            ->assertSee('Zanzibar Escape')
            ->assertSee('href="/air"', false);
    }

    public function test_the_section_is_hidden_when_no_deal_is_showing(): void
    {
        HomeDeal::query()->update(['is_active' => false]);

        $this->get(route('home'))->assertOk()->assertDontSee('<section class="tw-deals"', false);
    }

    public function test_any_staff_member_adds_a_deal_with_an_uploaded_image(): void
    {
        $this->actingAs($this->staff());
        $this->get(HomeDealResource::getUrl())->assertOk()->assertSee('Lagos - Heathrow');

        Livewire::test(CreateHomeDeal::class)
            ->fillForm([
                'image' => UploadedFile::fake()->image('dubai.jpg', 1200, 600),
                'kind' => 'Flight',
                'title' => 'Lagos - Dubai',
                'price' => 950000,
                'note' => 'Emirates',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $deal = HomeDeal::where('title', 'Lagos - Dubai')->sole();
        $this->assertStringStartsWith('deals/', $deal->image);
        Storage::disk('fleet_assets')->assertExists($deal->image);
        $this->assertSame(4, $deal->sort_order, 'A new deal goes after the others.');

        $this->get(route('home'))->assertSee('Lagos - Dubai')->assertSee('950,000');
    }

    public function test_a_replaced_upload_is_removed_but_the_original_pictures_are_kept(): void
    {
        $this->actingAs($this->staff('operations'));
        Storage::disk('fleet_assets')->put('deals/old.jpg', 'x');
        $deal = HomeDeal::create(['kind' => 'Hotel', 'title' => 'Old', 'image' => 'deals/old.jpg']);

        $deal->update(['image' => 'deals/new.jpg']);
        Storage::disk('fleet_assets')->assertMissing('deals/old.jpg');

        Storage::disk('fleet_assets')->put('figma/landing/deal-hotel.png', 'x');
        HomeDeal::where('title', 'Moroccan House Marrakech, MA')->sole()->delete();
        Storage::disk('fleet_assets')->assertExists('figma/landing/deal-hotel.png');
    }

    public function test_a_link_must_be_a_page_here_or_a_full_address(): void
    {
        $this->actingAs($this->staff());
        $deal = HomeDeal::firstOrFail();

        Livewire::test(EditHomeDeal::class, ['record' => $deal->getRouteKey()])
            ->fillForm(['link' => 'javascript:alert(1)'])
            ->call('save')
            ->assertHasFormErrors(['link']);
    }

    public function test_customers_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(HomeDealResource::getUrl())->assertForbidden();
    }
}
