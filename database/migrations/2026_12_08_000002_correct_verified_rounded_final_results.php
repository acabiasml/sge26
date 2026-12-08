<?php

use App\Models\StudentEnrollment;
use App\Support\FinalResultRoundingReview;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Matrículas e assinaturas da consulta protegida 48189706918.
        $verified = [
            51 => 'd51bb09e3cfdaba2a318bec102ca20f1b4e81be6cdac84288e4fb75a56129b23',
            53 => '8a8d0781ab4fd40a8efa1b59d071d9613ac1d4ea7d23b408ba591193175f112d',
            233 => '89d227b7729258f1f320afd27f9599c5da425a6f03635d34c42bf19ba9114ef2',
            240 => '3adfb7d348d297ac110738299191eb4338eacc12594b79e6534358f6f9958314',
            242 => '2119b5ac4bd0ce7e44e1f3e6804952ec0af46acfb1d4b9f6e3149dddad553a41',
            243 => '991cf4e906986b4a9bd5d868803bb0b8b40fa9b9abefe5d67b14308625e35b33',
            248 => 'ec047f4dc45f1b5795900baba5808617eebc74a219d21b2fae9e921b691455c2',
            249 => 'd9c838cdc98e844d6bed8b356843add0446240821264974e3be58addd53e16a5',
            258 => '6abcff26c52bb53b46aa9cb28de7b33f6650047b9b5c0153d1f38193d0275655',
            264 => '98979c4204fc62f62f60ca804aedb5d493d8aab32a6b8c53b71f14c0395e6c0e',
            266 => '45bfd2562ce812252d8414263ae68a62f7a85bf43a24c391e07c8210e7881deb',
            275 => 'b82cad8225360fadf63075977b3d34a01ab1f783cf86972e21991584ac510df8',
            278 => '65bd61d01da13d8c37023311a6349f8de1445ca7095372a391da81003eb63b67',
            285 => '6d9c3101be955a0b258e40e3a3bfa7f711d9675f6ee662290f46a7d2c5bb01db',
            287 => 'aaa527cc2f512733262a95113952e317bf9f2bfc5ea65e749b5d19522d1acef3',
            294 => 'a0e79291b9f5f366eaedde5e9adc90214189c47cac8810c7d05518e4247406d6',
            298 => 'bfc2c6a9cf31d98b0d2e0c807774ce82a15e7dfbfa2eefd1a5ac23c9054a1954',
            300 => '22edff24727aabd04f6562bccca338784a07585fb3bff1932b9abd93be35ee89',
            308 => '4c311200cc7d4dc528dc6750b8449f2ba6e6562f2e69e159ef893649a8a97a2c',
            314 => '6708fe0a1c29e151718d8274585afc708d9de5d34da1cf942bc04c30e82de815',
            315 => '6a1f2879cd2bd7f6155eb0116907621c2ffeb5b5707975e8ca2c2fc7c57fac65',
            316 => 'f75eaabaf29628c7de46fc33d426253c3266fe8ad0448b3d1dd4d32c2cda404d',
        ];

        if (StudentEnrollment::query()->whereKey(array_keys($verified))->exists()) {
            app(FinalResultRoundingReview::class)->correct($verified);
        }
    }

    public function down(): void
    {
        // Preserva os resultados corrigidos e a trilha de auditoria.
    }
};
