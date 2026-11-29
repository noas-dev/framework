<?php
declare(strict_types=1);

namespace Noas\Kernel;

use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

final class Container
{
    /** @var array<class-string, object> */
    private array $instances = [];
    
    /** @var array<class-string, callable(): object> */
    private array $factories = [];

    /**
    * @template T of object
    * @param class-string<T> $class
    * @param callable(): T $factory
    */
    public function bind(string $class, callable $factory): void
    {
        $this->factories[$class] = $factory;
    }

    /**
    * @template T of object
    * @param class-string<T> $class
    * @return T
    */
    public function get(string $class): object
    {
        if (isset($this->instances[$class])) {
            if (!$this->instances[$class] instanceof $class) {
                throw new RuntimeException("Cached instance does not implement {$class}.");
            }
            return $this->instances[$class];
        }
        if (isset($this->factories[$class])) {
            $instance = ($this->factories[$class])();
            if (!$instance instanceof $class) {
                throw new RuntimeException("Factory must return an instance of {$class}.");
            }
            return $this->instances[$class] = $instance;
        }
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new RuntimeException("Class {$class} is not instantiable.");
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $this->instances[$class] = new $class();
        }
        $dependencies = [];
        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                if ($param->isDefaultValueAvailable()) {
                    $dependencies[] = $param->getDefaultValue();
                    continue;
                }
                throw new RuntimeException("Cannot auto-wire parameter " . $param->getName() . " in {$class}.");
            }
            /** @var class-string $depClass */
            $depClass = $type->getName();
            $dependencies[] = $this->get($depClass);
        }
        return $this->instances[$class] = $reflection->newInstanceArgs($dependencies);
    }
}
