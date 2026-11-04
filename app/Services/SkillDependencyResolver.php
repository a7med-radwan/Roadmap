<?php

namespace App\Services;

class SkillDependencyResolver
{
    /**
     * Resolve skill dependencies into sequential learning stages using Kahn's Algorithm (Topological Sort).
     * Also detects circular dependencies (cycles) to prevent impossible roadmaps.
     *
     * @param  array<string, array<int, string>>  $dependencies  Map of skill => list of prerequisites
     * @return array{stages: array<int, array<int, string>>, has_cycle: bool, unresolved_skills: array<int, string>}
     */
    public function resolve(array $dependencies): array
    {
        $adjacencyList = [];
        $inDegree = [];

        // Normalize keys and prerequisites
        foreach ($dependencies as $skill => $prerequisites) {
            $normalizedSkill = strtolower(trim((string) $skill));
            if (! isset($inDegree[$normalizedSkill])) {
                $inDegree[$normalizedSkill] = 0;
                $adjacencyList[$normalizedSkill] = [];
            }

            foreach ($prerequisites as $prerequisite) {
                $normalizedPrereq = strtolower(trim((string) $prerequisite));
                if (! isset($inDegree[$normalizedPrereq])) {
                    $inDegree[$normalizedPrereq] = 0;
                    $adjacencyList[$normalizedPrereq] = [];
                }

                $adjacencyList[$normalizedPrereq][] = $normalizedSkill;
                $inDegree[$normalizedSkill]++;
            }
        }

        // Queue all skills that have zero prerequisites (In-Degree = 0)
        $queue = [];
        foreach ($inDegree as $skill => $deg) {
            if ($deg === 0) {
                $queue[] = $skill;
            }
        }

        $stages = [];
        $processedCount = 0;

        // Process wave by wave (Parallel Learning Waves)
        while (! empty($queue)) {
            $currentWave = $queue;
            $queue = [];
            $stages[] = $currentWave;

            foreach ($currentWave as $skill) {
                $processedCount++;

                foreach ($adjacencyList[$skill] as $dependentSkill) {
                    $inDegree[$dependentSkill]--;
                    if ($inDegree[$dependentSkill] === 0) {
                        $queue[] = $dependentSkill;
                    }
                }
            }
        }

        $totalSkills = count($inDegree);
        $hasCycle = ($processedCount < $totalSkills);

        $unresolvedSkills = [];
        if ($hasCycle) {
            foreach ($inDegree as $skill => $deg) {
                if ($deg > 0) {
                    $unresolvedSkills[] = $skill;
                }
            }
        }

        return [
            'stages' => $stages,
            'has_cycle' => $hasCycle,
            'unresolved_skills' => $unresolvedSkills,
        ];
    }

    /**
     * Structure raw missing skills into ordered learning milestones based on common domain prerequisites.
     *
     * @param  array<int, string>  $missingSkills
     * @param  array<string, array<int, string>>  $customKnowledgeGraph
     * @return array<int, array<int, string>>
     */
    public function orderSkillsWithDefaults(array $missingSkills, array $customKnowledgeGraph = []): array
    {
        $defaultPrerequisites = [
            'laravel' => ['php', 'oop'],
            'react' => ['javascript', 'html', 'css'],
            'vue' => ['javascript', 'html', 'css'],
            'angular' => ['typescript', 'javascript'],
            'kubernetes' => ['docker', 'linux basics'],
            'docker' => ['linux basics'],
            'ci/cd' => ['git', 'docker'],
            'microservices' => ['rest api', 'docker'],
            'machine learning' => ['python', 'statistics'],
            'deep learning' => ['machine learning', 'python'],
            'graphql' => ['rest api'],
            'next.js' => ['react', 'javascript'],
            'spring boot' => ['java', 'oop'],
        ];

        $knowledgeGraph = array_merge($defaultPrerequisites, $customKnowledgeGraph);
        $normalizedMissing = array_map(fn ($s) => strtolower(trim((string) $s)), $missingSkills);
        $missingLookup = array_flip($normalizedMissing);

        $dependenciesToResolve = [];
        foreach ($normalizedMissing as $skill) {
            $prereqs = $knowledgeGraph[$skill] ?? [];
            // Only enforce dependencies that are also in the missing skills list
            $filteredPrereqs = array_values(array_filter(
                $prereqs,
                fn ($prereq) => isset($missingLookup[$prereq])
            ));

            $dependenciesToResolve[$skill] = $filteredPrereqs;
        }

        $result = $this->resolve($dependenciesToResolve);

        return $result['stages'];
    }
}
