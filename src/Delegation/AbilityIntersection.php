<?php

declare(strict_types=1);

namespace Pandora\Delegation;

use Illuminate\Contracts\Config\Repository as Config;
use Pandora\Agents\Agent;
use Pandora\Mcp\RemoteToolResolver;
use Pandora\Runs\Run;
use Pandora\Tools\Tool;
use Pandora\Tools\ToolReference;
use Pandora\Tools\ToolRegistry;

/**
 * What a child run is allowed to do: the OVERLAP of what the parent run could
 * do and what the child agent is configured to do. Never the union, and never
 * the child agent's list on its own.
 *
 * The reasoning is short and it is the reason this class exists at all. Once a
 * run can start another run, the interesting question stops being "may this
 * actor do this?" and becomes "may this actor do this THROUGH something else?"
 * A support agent denied the shell does not need the shell if it can ask an
 * agent that has one. If delegation could ever produce an ability the parent
 * lacked, then every permission boundary in the product is decorative and the
 * way around it is one hop long.
 *
 * Computed ONCE, at delegation time, and frozen on the child run. Recomputing
 * per tool call would invite the two sides to drift -- an operator widening the
 * child agent's allowlist would retroactively widen a delegation the parent
 * authorized under narrower terms -- and would leave a trace that can only
 * answer "why was this allowed?" by re-deriving a history that has since
 * changed underneath it.
 *
 * See docs/architecture/security-model.md, T8.
 */
final class AbilityIntersection
{
    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly Config $config,
        private readonly RemoteToolResolver $remote,
    ) {}

    /**
     * The tool names a child of `$parent` running as `$childAgent` may request.
     *
     * Sorted, so two equal intersections are equal strings on a trace and a
     * diff between two child runs means something changed rather than that the
     * registry enumerated in a different order.
     *
     * @return list<string>
     */
    public function between(Run $parent, Agent $parentAgent, Agent $childAgent): array
    {
        $intersection = array_values(array_intersect(
            $this->abilitiesOf($parent, $parentAgent),
            $this->abilitiesOfAgent($childAgent),
        ));

        $intersection = $this->sameRemoteTool($intersection, $parentAgent, $childAgent);

        sort($intersection);

        return $intersection;
    }

    /**
     * Drop every remote name that does not mean the same tool to both sides.
     *
     * A remote name is not necessarily one tool: before shared global
     * namespaces were refused, two servers could both offer
     * `ledger-lookup_invoice`, and `RemoteToolResolver` picks the row by each
     * agent's own approvals. Matching on the name alone let a child approved
     * for server B's tool inherit the parent's approval of server A's, and
     * call B. So a remote name survives only if both agents' approvals point
     * at exactly one tool, and the same one; anything else fails closed.
     *
     * The parent's side is read from the parent AGENT's approvals even when
     * the parent run carries a frozen list: that list holds only names, and a
     * name the parent's agent no longer holds approval for is one it cannot
     * pass on.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private function sameRemoteTool(array $names, Agent $parentAgent, Agent $childAgent): array
    {
        $parentTools = $this->remoteToolIds($parentAgent);
        $childTools = $this->remoteToolIds($childAgent);

        return array_values(array_filter($names, static function (string $name) use ($parentTools, $childTools): bool {
            if (! isset($parentTools[$name]) && ! isset($childTools[$name])) {
                return true; // not a remote tool
            }

            $parent = $parentTools[$name] ?? [];
            $child = $childTools[$name] ?? [];

            return count($parent) === 1 && $parent === $child;
        }));
    }

    /**
     * @return array<string, list<string>> namespaced name => approved tool ids
     */
    private function remoteToolIds(Agent $agent): array
    {
        $ids = [];

        foreach ($this->remote->available($agent) as $tool) {
            $ids[$tool->name()][] = (string) $tool->tool->getKey();
        }

        return array_map(static fn (array $list): array => array_values(array_unique($list)), $ids);
    }

    /**
     * The tool names a RUN may request.
     *
     * A run that already carries an intersection is itself a child, and its
     * frozen list is the answer -- which is what makes the property hold at
     * depth. A grandchild intersects against its parent's already-narrowed set,
     * so abilities can only shrink as a tree deepens. Two hops cannot recover
     * what one hop gave up.
     *
     * @return list<string>
     */
    public function abilitiesOf(Run $run, Agent $agent): array
    {
        if ($run->effective_tools !== null) {
            return $run->effective_tools;
        }

        return $this->abilitiesOfAgent($agent);
    }

    /**
     * The tool names an AGENT may request -- authorization layer 2, resolved,
     * plus the remote tools it holds a live approval for.
     *
     * Deny beats allow, exactly as the gatekeeper reads it, and the
     * always-available tools are folded in so that a child does not lose the
     * ability to answer a question or report a refusal merely by being one.
     *
     * @return list<string>
     */
    public function abilitiesOfAgent(Agent $agent): array
    {
        /** @var list<string> $always */
        $always = $this->config->get('pandora.tools.always_available', []);

        $granted = array_merge($agent->allowedTools(), $always);
        $denied = $agent->deniedTools();

        $names = array_map(
            static fn (Tool $tool): string => $tool->name(),
            array_filter(
                $this->registry->all(),
                static fn (Tool $tool): bool => ToolReference::matches($tool, $granted)
                    && ! ToolReference::matches($tool, $denied),
            ),
        );

        // Remote tools are granted by approval rather than by the allowlist,
        // so they are folded in from the approvals -- still subject to the
        // deny list, exactly as the gatekeeper reads it. Leaving them out
        // would make every remote tool unreachable from a delegated run;
        // letting the gatekeeper skip the intersection for them instead was
        // the hole: a child reached remote tools its parent never held.
        foreach ($this->remote->available($agent) as $tool) {
            if (! ToolReference::matches($tool, $denied)) {
                $names[] = $tool->name();
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Abilities the child agent is configured with and did NOT receive,
     * because the parent did not have them to give.
     *
     * This direction, and not the other one. "The parent held X and the child
     * agent does not do X" is unremarkable -- it is just two agents being
     * different. "The child agent is configured for X and was refused it" is
     * T8 being enforced, and it is the line an operator needs when a delegate
     * behaves as though it were less capable than its own configuration says.
     *
     * Recorded on the delegation trace and audit entry, on ALLOWED delegations
     * as much as refused ones. "The child could not do X" is the question asked
     * after an incident, and answering it from two allowlists and a config file
     * some weeks later is how a wrong answer gets given confidently.
     *
     * @return list<string>
     */
    public function withheld(Run $parent, Agent $parentAgent, Agent $childAgent): array
    {
        $withheld = array_values(array_diff(
            $this->abilitiesOfAgent($childAgent),
            $this->abilitiesOf($parent, $parentAgent),
        ));

        sort($withheld);

        return $withheld;
    }
}
