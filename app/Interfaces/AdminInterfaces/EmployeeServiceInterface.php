<?php
namespace app\Interfaces\AdminInterfaces;
interface EmployeeServiceInterface
{
    /**
     * Create a new employee and their associated user record.
     *
     * @param array $data Validated employee data
     * @return bool
     * @throws \Exception
     */
    public function createEmployee(array $data): bool;
}