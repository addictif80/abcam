<?php

use App\Support\Net;

it('n\'autorise au balayage que des sous-réseaux privés pas trop larges', function (string $cidr, bool $ok) {
    expect(Net::isAllowedScanSubnet($cidr))->toBe($ok);
})->with([
    ['192.168.10.0/24', true], ['10.1.2.0/24', true], ['172.16.5.0/24', true], ['192.168.0.0/16', true],
    ['10.0.0.0/8', false], ['8.8.8.0/24', false], ['172.32.0.0/24', false], ['100.64.0.0/24', false],
    ['192.168.1.0/33', false], ['pas-un-cidr', false], ['0.0.0.0/0', false],
]);

it('reconnaît les hôtes de lien de confiance (privé + Tailscale)', function () {
    expect(Net::isTrustedLinkHost('100.101.102.103'))->toBeTrue();
    expect(Net::isTrustedLinkHost('192.168.1.5'))->toBeTrue();
    expect(Net::isTrustedLinkHost('8.8.8.8'))->toBeFalse();
    expect(Net::isTrustedLinkHost('100.128.0.1'))->toBeFalse();
});
