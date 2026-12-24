<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use App\Domain\Onboarding\Support\AgentTemplates;

/**
 * Cómo habla el agente y qué hace (0.89.0), en su **borrador**: el tono, los temas que atiende, lo que no usa un negocio de ese tipo
 * y las instrucciones por secciones. El tono, los temas y las habilidades se ponen solo si nadie los había elegido; de las
 * secciones entran las que falten. No prende el agente ni publica: eso lo hace una persona.
 */
final class AgentPart extends KitPart
{
    private const TONE = 'tone';

    private const SCOPE = 'scope';

    private const SKILLS = 'skills';

    private const SECTION = 'section:';

    public function key(): string
    {
        return 'agent';
    }

    public function module(): string
    {
        return 'ai_agent';
    }

    public function items(KitRun $run): array
    {
        $agent = $run->agent();
        $kit = $run->kit->agent;
        $chosen = fn (string $item, bool $has): string => $has || $run->ledger->find($this->key(), $item) !== null ? KitItem::HAVE : KitItem::NEW;
        $out = [new KitItem(self::TONE, __('kits.agent.tone'), $chosen(self::TONE, $agent->personality !== null), self::detail(['' => self::toneText($kit['personality'])]))];
        if ($kit['scope'] !== null) {
            $out[] = new KitItem(self::SCOPE, __('kits.agent.scope'), $chosen(self::SCOPE, trim((string) $agent->scope) !== ''), self::detail(['' => __('kits.agent.scope_text', ['scope' => $kit['scope']])]));
        }
        $off = $this->skillsOff($run);
        if ($off !== []) {
            $names = array_map(fn (string $skill): string => __('kits.agent.skills_off.'.$skill), array_keys($off));
            $out[] = new KitItem(self::SKILLS, __('kits.agent.skills'), $chosen(self::SKILLS, $agent->skills !== null), self::detail(['' => __('kits.agent.skills_text', ['list' => implode(', ', $names)])]));
        }

        return [...$out, ...$this->sections($run, $agent)];
    }

    public function apply(KitRun $run): array
    {
        $items = $this->items($run);
        $new = array_column(array_filter($items, fn (KitItem $i): bool => $i->state === KitItem::NEW), 'key');
        if ($new === []) {
            return $items;
        }
        $run->editAgent(function (AgentSettings $agent) use ($run, $new): void {
            $kit = $run->kit->agent;
            if (in_array(self::TONE, $new, true)) {
                $agent->personality = $kit['personality'];
                $run->ledger->put($this->key(), self::TONE, 'setting', null, KitText::hash($agent->personalityRules()));
            }
            if (in_array(self::SCOPE, $new, true)) {
                $agent->scope = $kit['scope'];
                $run->ledger->put($this->key(), self::SCOPE, 'setting', null, KitText::hash(trim((string) $agent->scope)));
            }
            if (in_array(self::SKILLS, $new, true)) {
                $agent->skills = $this->skillsOff($run);
                $run->ledger->put($this->key(), self::SKILLS, 'setting', null, KitText::hash($agent->skillRules()));
            }
            $add = array_values(array_filter($kit['sections'], fn (array $s): bool => in_array(self::SECTION.$s['key'], $new, true)));
            if ($add !== []) {
                $this->storeSections($agent, [...$agent->instructionSections(), ...$add]);
                $saved = array_column($agent->instructionSections(), null, 'key');
                foreach ($add as $section) {
                    $run->ledger->put($this->key(), self::SECTION.$section['key'], 'section', $section['key'], KitText::hash($saved[$section['key']] ?? $section));
                }
            }
        });

        return $items;
    }

    /** Se quita del borrador; lo que ya se publicó sigue en los chats hasta volver a publicar. */
    public function undo(KitRun $run, array $entries): array
    {
        $kept = [];
        $run->editAgent(function (AgentSettings $agent) use ($entries, &$kept): void {
            $sections = $agent->instructionSections();
            foreach ($entries as ['item' => $item, 'hash' => $hash]) {
                if ($item === self::TONE && $agent->personality !== null) {
                    KitText::hash($agent->personalityRules()) === $hash ? $agent->personality = null : $kept[] = __('kits.agent.tone');
                } elseif ($item === self::SCOPE && trim((string) $agent->scope) !== '') {
                    KitText::hash(trim((string) $agent->scope)) === $hash ? $agent->scope = null : $kept[] = __('kits.agent.scope');
                } elseif ($item === self::SKILLS && $agent->skills !== null) {
                    KitText::hash($agent->skillRules()) === $hash ? $agent->skills = null : $kept[] = __('kits.agent.skills');
                }
                foreach ($sections as $i => $section) {
                    if ($item === self::SECTION.$section['key']) {
                        if (KitText::hash($section) === $hash) {
                            unset($sections[$i]);
                        } else {
                            $kept[] = $section['title'];
                        }
                    }
                }
            }
            if (count($sections) !== count($agent->instructionSections())) {
                $this->storeSections($agent, array_values($sections));
            }
        });

        return $kept;
    }

    /** @return list<KitItem> */
    private function sections(KitRun $run, AgentSettings $agent): array
    {
        $current = $agent->instructionSections();
        $keys = array_column($current, 'key');
        $titles = array_map(fn (array $s): string => KitText::name($s['title']), $current);
        $left = AgentSettings::SECTIONS_MAX - count($current);
        $chars = AgentSettings::INSTRUCTIONS_MAX - $agent->instructionsLength();
        $out = [];
        foreach ($run->kit->agent['sections'] as $section) {
            $length = mb_strlen($section['body']);
            $mine = $run->ledger->find($this->key(), self::SECTION.$section['key']) !== null;
            $state = match (true) {
                in_array($section['key'], $keys, true) || in_array(KitText::name($section['title']), $titles, true) => KitItem::HAVE,
                $mine => KitItem::GONE,
                $left <= 0 || $length > $chars => KitItem::FULL,
                default => KitItem::NEW,
            };
            if ($state === KitItem::NEW) {
                $left--;
                $chars -= $length;
            }
            $out[] = new KitItem(self::SECTION.$section['key'], $section['title'], $state, self::detail(['' => $section['body']]), [], match (true) {
                $state === KitItem::FULL => (string) __('kits.full.sections', ['max' => AgentSettings::SECTIONS_MAX, 'chars' => number_format(AgentSettings::INSTRUCTIONS_MAX, 0, ',', '.')]),
                // La suya manda; se muestra la del oficio por si quiere sumarle algo.
                $state === KitItem::HAVE && ! $mine => (string) __('kits.notices.section_own'),
                default => null,
            });
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $sections */
    private function storeSections(AgentSettings $agent, array $sections): void
    {
        $agent->instruction_sections = AgentSettings::normalizeSections($sections);
        $agent->instructions = $agent->instructionsText($agent->instruction_sections);
    }

    /**
     * Lo que no usa un negocio de ese tipo (una clínica no arma carritos): lo mismo que apaga la plantilla del agente al empezar. A
     * uno que vende y presta servicios no se le apaga nada.
     *
     * @return array<string, false>
     */
    private function skillsOff(KitRun $run): array
    {
        $type = $run->context->businessType();
        $off = $type === 'both' ? [] : array_keys(array_filter(AgentTemplates::settings(AgentTemplates::recommended($run->kit->vertical, $type))['skills'], fn (bool $on): bool => ! $on));

        return array_fill_keys($off, false);
    }

    /** @param  array<string, string>  $p */
    private static function toneText(array $p): string
    {
        return __('kits.agent.tone_text', ['style' => __('kits.agent.style.'.($p['style'] ?? 'warm')), 'address' => __('kits.agent.address.'.($p['address'] ?? 'tu')),
            'emojis' => __('kits.agent.emojis.'.($p['emojis'] ?? 'few')), 'length' => __('kits.agent.length.'.($p['length'] ?? 'short'))]);
    }
}
