<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\MobileDeviceController;
use App\Models\MobileDevice;
use App\Services\MobilePushService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class MobilePushServiceTest extends TestCase
{
    public function test_der_to_jose_es256_converts_valid_der_signature_to_64_bytes(): void
    {
        $service = new MobilePushService();
        $method = new ReflectionMethod(MobilePushService::class, 'derToJoseEs256');

        // Construct a synthetic ASN.1 DER ECDSA signature with 33-byte r (leading 0x00) and 31-byte s
        $r = "\x00" . str_repeat("\x11", 32);
        $s = str_repeat("\x22", 31);
        $body = "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
        $der = "\x30" . chr(strlen($body)) . $body;

        $raw = $method->invoke($service, $der);

        $this->assertIsString($raw);
        $this->assertSame(64, strlen($raw));
        $this->assertSame(str_repeat("\x11", 32), substr($raw, 0, 32));
        $this->assertSame("\x00" . str_repeat("\x22", 31), substr($raw, 32, 32));
    }

    public function test_der_to_jose_es256_rejects_malformed_input(): void
    {
        $service = new MobilePushService();
        $method = new ReflectionMethod(MobilePushService::class, 'derToJoseEs256');

        $this->assertNull($method->invoke($service, 'not-a-der-signature'));
    }

    public function test_resolve_apns_environment_prefers_device_reported_value(): void
    {
        $service = new MobilePushService();
        $method = new ReflectionMethod(MobilePushService::class, 'resolveApnsEnvironment');

        $devDevice = new MobileDevice(['push_environment' => 'development']);
        $prodDevice = new MobileDevice(['push_environment' => 'production']);
        $legacyDevice = new MobileDevice();

        $this->assertSame('development', $method->invoke($service, $devDevice, ['sandbox' => false]));
        $this->assertSame('production', $method->invoke($service, $prodDevice, ['sandbox' => true]));
        $this->assertSame('development', $method->invoke($service, $legacyDevice, ['sandbox' => true]));
        $this->assertSame('production', $method->invoke($service, $legacyDevice, ['sandbox' => false]));
    }

    public function test_build_register_attributes_preserves_existing_push_token_when_incoming_is_empty(): void
    {
        $withoutToken = MobileDeviceController::buildRegisterAttributes(
            userId: 7,
            provider: 'apns',
            validated: ['device_name' => 'iPhone', 'push_environment' => null],
            incomingToken: '',
            hasPushEnvironmentCol: true
        );
        $this->assertArrayNotHasKey('push_token', $withoutToken);
        $this->assertArrayNotHasKey('push_environment', $withoutToken);

        $withToken = MobileDeviceController::buildRegisterAttributes(
            userId: 7,
            provider: 'apns',
            validated: ['device_name' => 'iPhone', 'push_environment' => 'development'],
            incomingToken: '63e5815e7fe8fd',
            hasPushEnvironmentCol: true
        );
        $this->assertSame('63e5815e7fe8fd', $withToken['push_token']);
        $this->assertSame('development', $withToken['push_environment']);
    }

    public function test_count_pending_leave_requests_for_non_approver_roles_returns_null_and_empty_classes_returns_zero(): void
    {
        $regularStudent = (object) [
            'role' => 'student',
            'student' => (object) ['is_class_admin' => false, 'class_id' => 1],
        ];
        $this->assertNull(AttendanceController::countPendingLeaveRequestsForUser($regularStudent));

        $parent = (object) ['role' => 'parent'];
        $this->assertNull(AttendanceController::countPendingLeaveRequestsForUser($parent));

        $dutyTeacher = (object) ['role' => 'duty_teacher'];
        $this->assertNull(AttendanceController::countPendingLeaveRequestsForUser($dutyTeacher));

        $teacherWithNoClasses = (object) ['role' => 'teacher'];
        $this->assertSame(0, AttendanceController::countPendingLeaveRequestsForUser($teacherWithNoClasses, []));
    }
}
