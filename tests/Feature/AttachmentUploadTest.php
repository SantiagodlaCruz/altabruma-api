<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatusEnum;
use App\Models\Attachment;
use App\Models\BusinessAsset;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionAndRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttachmentUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionAndRoleSeeder::class);
        Storage::fake('public');
    }

    private function adminToken(): string
    {
        $admin = User::factory()->create(['email' => 'admin-attach@example.com']);
        $admin->assignRole('admin');

        return $admin->createToken('test')->plainTextToken;
    }

    public function test_user_can_upload_and_replace_avatar(): void
    {
        $user = User::factory()->create(['email' => 'avatar@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $first = UploadedFile::fake()->image('avatar1.jpg', 200, 200)->size(500);
        $res = $this->withToken($token)
            ->postJson('/api/v1/account/profile/avatar', ['photo' => $first])
            ->assertOk();

        $firstUrl = $res->json('user.avatar_url');
        $this->assertNotEmpty($firstUrl);
        $this->assertSame(1, Attachment::where('collection', 'avatar')->count());

        // Subir una segunda foto debe reemplazar la anterior (replace: true), no acumularla.
        $second = UploadedFile::fake()->image('avatar2.jpg', 200, 200)->size(500);
        $res2 = $this->withToken($token)
            ->postJson('/api/v1/account/profile/avatar', ['photo' => $second])
            ->assertOk();

        $this->assertSame(1, Attachment::where('collection', 'avatar')->count());
        $this->assertNotSame($firstUrl, $res2->json('user.avatar_url'));

        $this->withToken($token)
            ->deleteJson('/api/v1/account/profile/avatar')
            ->assertOk()
            ->assertJsonPath('user.avatar_url', null);

        $this->assertSame(0, Attachment::where('collection', 'avatar')->count());
    }

    public function test_avatar_upload_rejects_invalid_file_type_and_oversized_file(): void
    {
        $user = User::factory()->create(['email' => 'avatar-invalid@example.com']);
        $user->assignRole('customer');
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/account/profile/avatar', [
                'photo' => UploadedFile::fake()->create('document.pdf', 500, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->withToken($token)
            ->postJson('/api/v1/account/profile/avatar', [
                'photo' => UploadedFile::fake()->image('too-big.jpg')->size(6000),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->assertSame(0, Attachment::where('collection', 'avatar')->count());
    }

    public function test_admin_can_upload_and_delete_equipment_photos(): void
    {
        $token = $this->adminToken();

        $asset = BusinessAsset::create([
            'asset_code' => BusinessAsset::generateAssetCode(),
            'name' => 'Cámara de prueba',
            'category' => 'contenido_foto_video',
            'quantity' => 1,
            'unit_cost_mxn' => 1000,
            'total_cost_mxn' => 1000,
            'status' => 'active',
        ]);

        $upload = $this->withToken($token)
            ->postJson("/api/v1/admin/assets/{$asset->id}/photos", [
                'photo' => UploadedFile::fake()->image('equipo.jpg')->size(500),
            ])
            ->assertStatus(201);

        $photoId = $upload->json('photo.id');
        $this->assertNotEmpty($upload->json('photo.url'));

        $listed = $this->withToken($token)->getJson('/api/v1/admin/assets')->assertOk();
        $this->assertCount(1, $listed->json('assets.0.photos'));

        $this->withToken($token)
            ->deleteJson("/api/v1/admin/assets/{$asset->id}/photos/{$photoId}")
            ->assertOk();

        $this->assertSame(0, Attachment::where('collection', 'equipment_photo')->count());
    }

    public function test_deleting_equipment_photo_through_wrong_asset_is_rejected(): void
    {
        $token = $this->adminToken();

        $assetA = BusinessAsset::create([
            'asset_code' => BusinessAsset::generateAssetCode(),
            'name' => 'Equipo A',
            'category' => 'otros',
            'quantity' => 1,
            'unit_cost_mxn' => 100,
            'total_cost_mxn' => 100,
            'status' => 'active',
        ]);
        $assetB = BusinessAsset::create([
            'asset_code' => BusinessAsset::generateAssetCode(),
            'name' => 'Equipo B',
            'category' => 'otros',
            'quantity' => 1,
            'unit_cost_mxn' => 100,
            'total_cost_mxn' => 100,
            'status' => 'active',
        ]);

        $upload = $this->withToken($token)
            ->postJson("/api/v1/admin/assets/{$assetA->id}/photos", [
                'photo' => UploadedFile::fake()->image('a.jpg')->size(500),
            ])
            ->assertStatus(201);

        $photoId = $upload->json('photo.id');

        $this->withToken($token)
            ->deleteJson("/api/v1/admin/assets/{$assetB->id}/photos/{$photoId}")
            ->assertStatus(404);

        $this->assertSame(1, Attachment::where('collection', 'equipment_photo')->count());
    }

    public function test_admin_can_upload_and_delete_inventory_item_photos(): void
    {
        $token = $this->adminToken();

        $warehouse = Warehouse::create(['name' => 'Principal', 'code' => 'MAIN']);
        $item = InventoryItem::create([
            'warehouse_id' => $warehouse->id,
            'internal_code' => 'TEST-ITEM-1',
            'name' => 'Grano de prueba',
            'item_type' => 'green_coffee_bulk',
            'unit_of_measure' => 'kg',
        ]);

        $upload = $this->withToken($token)
            ->postJson("/api/v1/admin/inventory-panel/items/{$item->id}/photos", [
                'photo' => UploadedFile::fake()->image('item.jpg')->size(500),
            ])
            ->assertStatus(201);

        $photoId = $upload->json('photo.id');

        $this->withToken($token)
            ->deleteJson("/api/v1/admin/inventory-panel/items/{$item->id}/photos/{$photoId}")
            ->assertOk();

        $this->assertSame(0, Attachment::where('collection', 'inventory_photo')->count());
    }

    public function test_guest_can_upload_payment_receipt_via_tracking_token_and_admin_can_delete_it(): void
    {
        $order = Order::create([
            'order_number' => 'ALT-TEST-0001',
            'status' => OrderStatusEnum::PendingPayment,
            'public_tracking_token' => (string) Str::uuid(),
            'is_guest_order' => true,
            'guest_name' => 'Invitado SPEI',
            'guest_email' => 'invitado-spei@example.com',
            'guest_phone' => '9611234567',
            'subtotal_mxn' => 500,
            'grand_total_mxn' => 500,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Invitado SPEI',
                'street' => 'Calle 1',
                'ext_number' => '1',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
                'country_code' => 'MX',
            ],
        ]);

        $upload = $this->postJson("/api/v1/orders/track/{$order->public_tracking_token}/payment-receipt", [
            'receipt' => UploadedFile::fake()->create('comprobante.pdf', 800, 'application/pdf'),
        ])->assertStatus(201);

        $receiptId = $upload->json('receipt.id');
        $this->assertSame(1, Attachment::where('collection', 'payment_receipt')->count());

        $token = $this->adminToken();

        $detail = $this->withToken($token)
            ->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk();
        $this->assertCount(1, $detail->json('order.payment_receipts'));

        $this->withToken($token)
            ->deleteJson("/api/v1/admin/orders/{$order->id}/payment-receipts/{$receiptId}")
            ->assertOk();

        $this->assertSame(0, Attachment::where('collection', 'payment_receipt')->count());
    }

    public function test_payment_receipt_upload_rejects_unsupported_file_type(): void
    {
        $order = Order::create([
            'order_number' => 'ALT-TEST-0002',
            'status' => OrderStatusEnum::PendingPayment,
            'public_tracking_token' => (string) Str::uuid(),
            'is_guest_order' => true,
            'guest_name' => 'Invitado Rechazo',
            'guest_email' => 'rechazo@example.com',
            'guest_phone' => '9611234567',
            'subtotal_mxn' => 500,
            'grand_total_mxn' => 500,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Invitado Rechazo',
                'street' => 'Calle 1',
                'ext_number' => '1',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
                'country_code' => 'MX',
            ],
        ]);

        $this->postJson("/api/v1/orders/track/{$order->public_tracking_token}/payment-receipt", [
            'receipt' => UploadedFile::fake()->create('virus.exe', 100, 'application/octet-stream'),
        ])->assertStatus(422)->assertJsonValidationErrors(['receipt']);

        $this->assertSame(0, Attachment::where('collection', 'payment_receipt')->count());
    }

    public function test_payment_receipt_rejects_paid_orders_and_enforces_max_limit(): void
    {
        $paidOrder = Order::create([
            'order_number' => 'ALT-TEST-0003',
            'status' => OrderStatusEnum::PaymentConfirmed,
            'public_tracking_token' => (string) Str::uuid(),
            'is_guest_order' => true,
            'guest_name' => 'Pagado',
            'guest_email' => 'pagado@example.com',
            'guest_phone' => '9611234567',
            'subtotal_mxn' => 500,
            'grand_total_mxn' => 500,
            'paid_at' => now(),
            'shipping_address_snapshot' => [
                'recipient_name' => 'Pagado',
                'street' => 'Calle 1',
                'ext_number' => '1',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
                'country_code' => 'MX',
            ],
        ]);

        $this->postJson("/api/v1/orders/track/{$paidOrder->public_tracking_token}/payment-receipt", [
            'receipt' => UploadedFile::fake()->create('comprobante.pdf', 300, 'application/pdf'),
        ])->assertStatus(422);

        $pendingOrder = Order::create([
            'order_number' => 'ALT-TEST-0004',
            'status' => OrderStatusEnum::PendingPayment,
            'public_tracking_token' => (string) Str::uuid(),
            'is_guest_order' => true,
            'guest_name' => 'Limite',
            'guest_email' => 'limite@example.com',
            'guest_phone' => '9611234567',
            'subtotal_mxn' => 500,
            'grand_total_mxn' => 500,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Limite',
                'street' => 'Calle 1',
                'ext_number' => '1',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
                'country_code' => 'MX',
            ],
        ]);

        for ($i = 1; $i <= 3; $i++) {
            $this->postJson("/api/v1/orders/track/{$pendingOrder->public_tracking_token}/payment-receipt", [
                'receipt' => UploadedFile::fake()->create("r{$i}.pdf", 200, 'application/pdf'),
            ])->assertStatus(201);
        }

        $this->postJson("/api/v1/orders/track/{$pendingOrder->public_tracking_token}/payment-receipt", [
            'receipt' => UploadedFile::fake()->create('r4.pdf', 200, 'application/pdf'),
        ])->assertStatus(422);

        $this->assertSame(3, Attachment::where('collection', 'payment_receipt')->count());
    }

    public function test_equipment_photo_upload_enforces_max_limit(): void
    {
        $token = $this->adminToken();
        $asset = BusinessAsset::create([
            'asset_code' => BusinessAsset::generateAssetCode(),
            'name' => 'Equipo Límite',
            'category' => 'otros',
            'quantity' => 1,
            'unit_cost_mxn' => 500,
            'total_cost_mxn' => 500,
            'status' => 'active',
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $this->withToken($token)
                ->postJson("/api/v1/admin/assets/{$asset->id}/photos", [
                    'photo' => UploadedFile::fake()->image("p{$i}.jpg")->size(200),
                ])
                ->assertStatus(201);
        }

        $this->withToken($token)
            ->postJson("/api/v1/admin/assets/{$asset->id}/photos", [
                'photo' => UploadedFile::fake()->image('p7.jpg')->size(200),
            ])
            ->assertStatus(422);

        $this->assertSame(6, Attachment::where('collection', 'equipment_photo')->count());
    }

    public function test_uploaded_images_are_resized_and_compressed_to_webp_while_pdfs_stay_intact(): void
    {
        $token = $this->adminToken();

        // 1) Equipo: PNG 2000x1500 -> WebP 1600x1200
        $asset = BusinessAsset::create([
            'asset_code' => BusinessAsset::generateAssetCode(),
            'name' => 'Equipo HD',
            'category' => 'contenido_foto_video',
            'quantity' => 1,
            'unit_cost_mxn' => 1500,
            'total_cost_mxn' => 1500,
            'status' => 'active',
        ]);

        $this->withToken($token)
            ->postJson("/api/v1/admin/assets/{$asset->id}/photos", [
                'photo' => UploadedFile::fake()->image('equipo-hd.png', 2000, 1500),
            ])
            ->assertStatus(201);

        $equipmentAttachment = Attachment::where('collection', 'equipment_photo')->firstOrFail();
        $this->assertSame('image/webp', $equipmentAttachment->mime_type);
        $this->assertStringEndsWith('.webp', $equipmentAttachment->path);

        $equipmentBytes = Storage::disk('public')->get($equipmentAttachment->path);
        $equipmentInfo = getimagesizefromstring($equipmentBytes);
        $this->assertIsArray($equipmentInfo);
        $this->assertSame([1600, 1200, IMAGETYPE_WEBP], [$equipmentInfo[0], $equipmentInfo[1], $equipmentInfo[2]]);

        // 2) Avatar: JPEG 1200x1200 -> WebP 512x512
        $user = User::factory()->create(['email' => 'avatar-webp@example.com']);
        $user->assignRole('customer');
        $userToken = $user->createToken('test')->plainTextToken;

        $this->withToken($userToken)
            ->postJson('/api/v1/account/profile/avatar', [
                'photo' => UploadedFile::fake()->image('avatar-hd.jpg', 1200, 1200),
            ])
            ->assertOk();

        $avatarAttachment = Attachment::where('collection', 'avatar')->firstOrFail();
        $this->assertSame('image/webp', $avatarAttachment->mime_type);
        $this->assertStringEndsWith('.webp', $avatarAttachment->path);

        $avatarBytes = Storage::disk('public')->get($avatarAttachment->path);
        $avatarInfo = getimagesizefromstring($avatarBytes);
        $this->assertIsArray($avatarInfo);
        $this->assertSame([512, 512, IMAGETYPE_WEBP], [$avatarInfo[0], $avatarInfo[1], $avatarInfo[2]]);

        // 3) Comprobante PDF: se mantiene intacto como application/pdf / .pdf
        $order = Order::create([
            'order_number' => 'ALT-TEST-WEBP-PDF',
            'status' => OrderStatusEnum::PendingPayment,
            'public_tracking_token' => (string) Str::uuid(),
            'is_guest_order' => true,
            'guest_name' => 'Cliente PDF',
            'guest_email' => 'pdf-webp@example.com',
            'guest_phone' => '9611234567',
            'subtotal_mxn' => 500,
            'grand_total_mxn' => 500,
            'shipping_address_snapshot' => [
                'recipient_name' => 'Cliente PDF',
                'street' => 'Calle 1',
                'ext_number' => '1',
                'neighborhood' => 'Centro',
                'city' => 'Tuxtla Gutiérrez',
                'state_code' => 'CHIS',
                'state_name' => 'Chiapas',
                'postal_code' => '29000',
                'country_code' => 'MX',
            ],
        ]);

        $this->postJson("/api/v1/orders/track/{$order->public_tracking_token}/payment-receipt", [
            'receipt' => UploadedFile::fake()->create('comprobante.pdf', 350, 'application/pdf'),
        ])->assertStatus(201);

        $pdfAttachment = Attachment::where('collection', 'payment_receipt')->firstOrFail();
        $this->assertSame('application/pdf', $pdfAttachment->mime_type);
        $this->assertStringEndsWith('.pdf', $pdfAttachment->path);
    }
}
