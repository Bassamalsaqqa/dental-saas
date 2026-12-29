<?php
declare(strict_types=1);

namespace App\Services;

/** Immutable chrome palette contract. Never themes diagnostic SVG or signed/print evidence. */
final class StudioThemeCatalog
{
    public const VERSION = 1;
    public const DEFAULT_PRESET = 'studio-forest';
    private const BASE = [
        'ink'=>'#132f2b',
        'ink-muted'=>'#4b645e',
        'frame'=>'#103e36',
        'frame-deep'=>'#0c342e',
        'frame-raised'=>'#235449',
        'frame-hover'=>'#235449',
        'on-frame'=>'#ffffff',
        'on-frame-muted'=>'#add0c4',
        'action'=>'#10634f',
        'action-hover'=>'#074c3c',
        'action-secondary'=>'#cbded4',
        'action-secondary-hover'=>'#c8e1d5',
        'focus'=>'#146cbb',
        'selected'=>'#c9f4a7',
        'selected-soft'=>'#e3f3eb',
        'canvas'=>'#ebf1ee',
        'outer'=>'#e6efeb',
        'surface'=>'#ffffff',
        'surface-raised'=>'#f3f7f5',
        'surface-tonal'=>'#e6efeb',
        'surface-heading'=>'#f3f7f5',
        'surface-strong'=>'#dae8e1',
        'surface-hover'=>'#e6efeb',
        'surface-active'=>'#e3f3eb',
        'control'=>'#e6efeb',
        'line'=>'#e1eae6',
        'line-strong'=>'#becfc3',
        'success'=>'#075945',
        'success-soft'=>'#d5f2e3',
        'warning'=>'#7b4708',
        'warning-soft'=>'#ffedc9',
        'danger'=>'#9b2e37',
        'danger-soft'=>'#ffe4e3',
        'info'=>'#235580',
        'info-soft'=>'#e1eefc',
        'avatar-olive'=>'#dde2b4',
        'avatar-olive-ink'=>'#485523',
        'avatar-copper'=>'#ecd4be',
        'avatar-copper-ink'=>'#785035',
        'on-action'=>'#ffffff',
        'on-selected'=>'#103e36',
        'link'=>'#10634f',
        'control-border'=>'#5d7063',
        'on-info'=>'#f3f7ef',
    ];

    /** Reading surfaces stay light; Deep Charcoal deliberately darkens chrome, not clinical documents. */
    public static function presets(): array
    {
        return [
            'studio-forest' => [],
            'sandstone-copper' => [
                'frame'=>'#49362d','frame-deep'=>'#30241f','frame-raised'=>'#60473a','frame-hover'=>'#684b3c',
                'ink'=>'#35291f','ink-muted'=>'#625044','action'=>'#75432b','action-hover'=>'#653821',
                'link'=>'#75432b','info'=>'#5b4535','focus'=>'#855332','on-selected'=>'#35291f',
                'canvas'=>'#f1e9dc','outer'=>'#e7dbc8','surface'=>'#fbf5e9','surface-raised'=>'#f5eddf',
                'surface-tonal'=>'#eee2cf','surface-heading'=>'#e9d8be','surface-strong'=>'#eadcc5',
                'surface-hover'=>'#ecdfc9','surface-active'=>'#e6d5b7','control'=>'#f0e5d2',
                'selected'=>'#e7d3a2','selected-soft'=>'#eedfb9','control-border'=>'#89715b',
                'on-frame-muted'=>'#ead8c7','line'=>'#d5c5ae','line-strong'=>'#baa58c',
            ],
            'slate-sage' => [
                'on-frame-muted'=>'#d2e6dd',
                'frame'=>'#293e43','frame-deep'=>'#1c2c31','frame-raised'=>'#3a5156','frame-hover'=>'#415b60',
                'ink'=>'#213438','ink-muted'=>'#465e60','action'=>'#345d58','action-hover'=>'#284e4b',
                'link'=>'#345d58','info'=>'#34514e','focus'=>'#416b65','on-selected'=>'#213438',
                'canvas'=>'#e9efec','outer'=>'#dce6e1','surface'=>'#f4f7f3','surface-raised'=>'#eaf1ec',
                'surface-tonal'=>'#e2ece4','surface-heading'=>'#dbe7de','surface-strong'=>'#dce8df',
                'surface-hover'=>'#dce9dd','surface-active'=>'#d2e3d3','control'=>'#e4eee6',
                'selected'=>'#d0dfb0','selected-soft'=>'#deebc7','control-border'=>'#607169',
            ],
            'deep-charcoal' => [
                'frame'=>'#303238','frame-deep'=>'#202126','frame-raised'=>'#42454a','frame-hover'=>'#4b4e52',
                'ink'=>'#272d2b','ink-muted'=>'#505c57','action'=>'#3d5950','action-hover'=>'#304a42',
                'link'=>'#3d5950','info'=>'#3d5148','focus'=>'#506b5b','on-selected'=>'#272d2b',
                'canvas'=>'#eaeeea','outer'=>'#dce2dc','surface'=>'#f6f7f0','surface-raised'=>'#edf1e9',
                'surface-tonal'=>'#e4eadd','surface-heading'=>'#dce5d7','surface-strong'=>'#dde6d7',
                'surface-hover'=>'#dce7d6','surface-active'=>'#d4e3c9','control'=>'#e7eddf',
                'selected'=>'#d2dfac','selected-soft'=>'#e0e9c4','control-border'=>'#62725e',
            ],
            'high-contrast' => [
                'ink'=>'#101b17','ink-muted'=>'#243b2f','frame'=>'#10251c','frame-deep'=>'#09180f',
                'frame-raised'=>'#1b3528','frame-hover'=>'#254131','on-frame'=>'#fffff1','on-frame-muted'=>'#f1f7db',
                'action'=>'#17442b','action-hover'=>'#103320','on-action'=>'#fffff1','link'=>'#17442b',
                'focus'=>'#17442b','on-selected'=>'#101b17','selected'=>'#e3efac','selected-soft'=>'#edf5c7',
                'canvas'=>'#f4f6e9','outer'=>'#e8eedb','surface'=>'#fffff1','surface-raised'=>'#f6f8e9',
                'surface-tonal'=>'#eff4de','surface-heading'=>'#e8efd3','surface-strong'=>'#edf2db',
                'surface-hover'=>'#eaf2d6','surface-active'=>'#e3edc9','control'=>'#f1f5e3',
                'control-border'=>'#445d48','line-strong'=>'#71816b',
            ],
        ];
    }

    /** Catalog availability affects new selections, never existing clinic history or retained colors. */
    public static function normalizePolicy(array $input): array
    {
        if (array_diff(array_keys($input), ['schema','enabled']) || ($input['schema'] ?? 1) !== 1) {
            throw new \DomainException('Unsupported theme catalog policy.');
        }
        $enabled = $input['enabled'] ?? array_keys(self::presets());
        if (!is_array($enabled) || !array_is_list($enabled) || !$enabled || count($enabled) > count(self::presets())) {
            throw new \DomainException('Choose at least one known preset.');
        }
        foreach ($enabled as $id) if (!is_string($id) || !array_key_exists($id,self::presets())) throw new \DomainException('Unknown catalog preset.');
        if (count(array_unique($enabled)) !== count($enabled)) throw new \DomainException('Duplicate catalog preset.');
        // Stable source order makes equivalent administrative retries exact no-ops.
        return ['schema'=>1,'enabled'=>array_values(array_intersect(array_keys(self::presets()), $enabled))];
    }

    /** Human task groups share the same complete role whitelist; no second token authority. */
    public static function roleGroups(): array
    {
        return [
            'navigation'=>['frame','frame-deep','frame-raised','frame-hover','on-frame','on-frame-muted'],
            'surfaces'=>['canvas','outer','surface','surface-raised','surface-tonal','surface-heading','surface-strong','surface-hover','surface-active','control'],
            'text'=>['ink','ink-muted','link'],
            'actions'=>['action','action-hover','action-secondary','action-secondary-hover','on-action','selected','selected-soft','on-selected'],
            'boundaries'=>['line','line-strong','focus','control-border'],
            'status'=>['success','success-soft','warning','warning-soft','danger','danger-soft','info','info-soft','on-info'],
            'identity'=>['avatar-olive','avatar-olive-ink','avatar-copper','avatar-copper-ink'],
        ];
    }

    public static function roles(): array
    {
        return array_keys(self::BASE);
    }

    public static function palette(string $preset): array
    {
        $presets = self::presets();
        if (!array_key_exists($preset, $presets)) {
            throw new \DomainException('Unknown theme preset.');
        }
        return array_replace(self::BASE, $presets[$preset]);
    }

    /** Canonical complete palette freezes explicit clinic choices against future platform changes. */
    public static function normalize(array $input): array
    {
        if (array_diff(array_keys($input), ['schema','preset','colors','density','text_size','scale'])) {
            throw new \DomainException('Unknown theme property.');
        }
        if (($input['schema'] ?? self::VERSION) !== self::VERSION) {
            throw new \DomainException('Unsupported theme schema.');
        }
        $preset = $input['preset'] ?? self::DEFAULT_PRESET;
        if (!is_string($preset)) throw new \DomainException('Invalid theme preset.');
        $colors = $input['colors'] ?? [];
        if (!is_array($colors) || array_diff(array_keys($colors), self::roles())) {
            throw new \DomainException('Unknown theme color role.');
        }
        foreach ($colors as $role => $value) {
            if (!is_string($value) || !preg_match('/\A#[0-9a-fA-F]{6}\z/D', $value)) {
                throw new \DomainException('Theme colors must be six-digit HEX values.');
            }
            $colors[$role] = strtolower($value);
        }
        $scale = $input['scale'] ?? 'compact';
        if (!in_array($scale, ['compact','comfortable'], true)) throw new \DomainException('Unsupported interface scale.');
        $density = $input['density'] ?? 'comfortable';
        $textSize = $input['text_size'] ?? 'standard';
        if (!in_array($density, ['comfortable','compact'], true) || !in_array($textSize, ['standard','large'], true)) {
            throw new \DomainException('Unsupported theme layout option.');
        }
        $palette = array_replace(self::palette($preset), $colors);
        // Complete saved palettes predate the two secondary roles. If the new
        // defaults clash with their ink, reuse already validated surface pairs.
        $secondary = ['action-secondary','action-secondary-hover'];
        if (isset($input['schema']) && array_values(array_diff(self::roles(), array_keys($colors))) === $secondary) {
            foreach ($secondary as $role) {
                if (self::contrast($palette['ink'], $palette[$role]) < 4.5) {
                    $palette['action-secondary'] = $palette['surface-strong'];
                    $palette['action-secondary-hover'] = $palette['surface-active'];
                    break;
                }
            }
        }
        $failures = self::contrastFailures($palette);
        if ($failures) {
            throw new StudioThemeContrastException(array_intersect_key(self::contrastPairs(), $failures));
        }
        return ['schema'=>self::VERSION,'preset'=>$preset,'colors'=>$palette,'density'=>$density,'text_size'=>$textSize,'scale'=>$scale];
    }

    /** Explicit consumer pairs: decorative separators are not represented as essential control borders. */
    public static function contrastPairs(): array
    {
        $pairs = [];
        $surfaces = ['canvas','outer','surface','surface-raised','surface-tonal','surface-heading','surface-strong','surface-hover','surface-active','control','selected','selected-soft'];
        foreach (['ink','ink-muted','frame'] as $foreground) {
            foreach ($surfaces as $background) $pairs[$foreground.'/'.$background] = [$foreground,$background,4.5];
        }
        foreach (['action-secondary','action-secondary-hover'] as $background) {
            $pairs['ink/'.$background] = ['ink',$background,4.5];
        }
        foreach (['on-frame','on-frame-muted'] as $foreground) {
            foreach (['frame','frame-deep','frame-raised','frame-hover'] as $background) $pairs[$foreground.'/'.$background] = [$foreground,$background,4.5];
        }
        foreach (['action','action-hover','frame'] as $background) $pairs['on-action/'.$background] = ['on-action',$background,4.5];
        foreach (['selected','selected-soft','surface-active'] as $background) $pairs['on-selected/'.$background] = ['on-selected',$background,4.5];
        foreach (['surface','canvas','control','outer','surface-raised','selected-soft'] as $background) $pairs['link/'.$background] = ['link',$background,4.5];
        $pairs['on-info/info'] = ['on-info','info',4.5];
        foreach (['success','warning','danger','info'] as $state) $pairs[$state.'/'.$state.'-soft'] = [$state,$state.'-soft',4.5];
        // Actual retained shared consumers: nav links, secondary buttons, action links and status buttons.
        foreach (['frame','frame-raised','frame-hover'] as $background) {
            $pairs['surface-heading/'.$background] = ['surface-heading',$background,4.5];
            $pairs['selected/'.$background] = ['selected',$background,3.0];
        }
        foreach (['action','action-hover','danger','success','info'] as $background) $pairs['on-frame/'.$background] = ['on-frame',$background,4.5];
        foreach (['surface','surface-raised','canvas','outer','control','surface-strong'] as $background) {
            $pairs['info/'.$background] = ['info',$background,4.5];
            $pairs['action/'.$background] = ['action',$background,4.5];
        }
        foreach (['olive','copper'] as $avatar) $pairs['avatar-'.$avatar] = ['avatar-'.$avatar.'-ink','avatar-'.$avatar,4.5];
        foreach (['surface','control','canvas','surface-active','selected'] as $background) {
            $pairs['focus/'.$background] = ['focus',$background,3.0];
            $pairs['control-border/'.$background] = ['control-border',$background,3.0];
        }
        return $pairs;
    }

    public static function contrastFailures(array $colors): array
    {
        $failures = [];
        foreach (self::contrastPairs() as $name => [$foreground,$background,$minimum]) {
            if (!isset($colors[$foreground], $colors[$background]) || self::contrast($colors[$foreground], $colors[$background]) + 0.000001 < $minimum) {
                $failures[$name] = $minimum;
            }
        }
        return $failures;
    }

    public static function contrast(string $a, string $b): float
    {
        $values = [];
        foreach ([$a,$b] as $hex) {
            if (!preg_match('/\A#[0-9a-fA-F]{6}\z/D', $hex)) throw new \DomainException('Invalid contrast color.');
            $channels = [];
            foreach ([1,3,5] as $offset) {
                $channel = hexdec(substr($hex, $offset, 2)) / 255;
                $channels[] = $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            }
            $values[] = $channels[0]*0.2126 + $channels[1]*0.7152 + $channels[2]*0.0722;
        }
        return (max($values)+0.05)/(min($values)+0.05);
    }

    /** Safe first-paint declaration map; only normalized keys and hexadecimal values can reach CSS. */
    public static function css(array $input): string
    {
        $theme = self::normalize($input);
        $rules = [];
        foreach ($theme['colors'] as $role => $color) $rules[] = '--color-'.$role.':'.$color;
        return ':root{'.implode(';', $rules).';'.self::layoutDeclarations($theme).'}';
    }
    /** Fixed layout declarations only. Control Plane can use these without inheriting tenant colors. */
    public static function layoutCss(array $input): string
    {
        return ':root{'.self::layoutDeclarations(self::normalize($input)).'}';
    }

    private static function layoutDeclarations(array $theme): string
    {
        $compact=$theme['scale']==='compact';
        $large=$theme['text_size']==='large';
        $sizes=[10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,31,32,34,36,38,40,42,44,46,48,50,52,56,60,64,72];
        $reduced=[15=>14,16=>16,17=>16,18=>17,19=>18,20=>19,21=>20,22=>20,23=>21,24=>22,25=>23,26=>24,27=>25,28=>26,29=>27,30=>28,31=>29,32=>30,34=>32,36=>34,38=>36,40=>38,42=>40,44=>40,46=>42,48=>44,50=>46,52=>48,56=>52,60=>56,64=>60,72=>66];
        $rules=[];
        foreach($sizes as $size){
            $resolved=max(14,$compact?($reduced[$size]??$size):$size);
            if($large)$resolved+=2;
            $rules[]='--studio-font-'.$size.':'.($resolved/16).'rem';
        }
        $rules[]='--text-body:'.($large?'1.25rem':($compact?'1rem':'1.125rem'));
        $rules[]='--grid-row-height:'.($large?'104px':($theme['density']==='compact'?'80px':($compact?'84px':'96px')));
        $rules[]='--grid-heading-height:'.($large?'52px':($compact?'44px':'48px'));
        foreach(['nav-width'=>[244,260],'nav-narrow'=>[202,238],'toolbar'=>[80,80],'toolbar-mobile'=>[64,68],'canvas-block'=>[30,38],'canvas-inline'=>[28,36],'panel-space'=>[20,24],'section-gap'=>[20,24],'field-height'=>[50,52],'nav-height'=>[42,46]] as $role=>$values){
            $rules[]='--ui-'.$role.':'.$values[$compact?0:1].'px';
        }
        return implode(';',$rules);
    }

}
