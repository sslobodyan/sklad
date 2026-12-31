<?php

class UserMenuPermissionModel extends Model
{
    protected string $table = 'user_menu_permissions';

    public function getUserPermissions(string $ncUser): array
    {
        $rows = $this->db->query(
            "SELECT menu_item_id, access_level FROM user_menu_permissions WHERE nc_user = ?",
            [$ncUser]
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['menu_item_id']] = $row['access_level'];
        }

        return $result;
    }

    public function setUserPermissions(string $ncUser, array $permissions): bool
    {
        try {
            $this->db->query("START TRANSACTION");

            $this->db->query("DELETE FROM user_menu_permissions WHERE nc_user = ?", [$ncUser]);

            foreach ($permissions as $menuItemId => $accessLevel) {
                if ($accessLevel !== 'none' && !empty($accessLevel)) {
                    $this->db->query(
                        "INSERT INTO user_menu_permissions (nc_user, menu_item_id, access_level) VALUES (?, ?, ?)",
                        [$ncUser, $menuItemId, $accessLevel]
                    );
                }
            }

            $this->db->query("COMMIT");
            return true;
        } catch (Exception $e) {
            $this->db->query("ROLLBACK");
            return false;
        }
    }

    public function ensureDashboardViewPermission(string $ncUser): bool
    {
        if ($ncUser === '') {
            return false;
        }

        $activeCount = (int)($this->db->query(
            "SELECT COUNT(*) AS cnt
             FROM user_menu_permissions ump
             INNER JOIN menu_items m ON m.id = ump.menu_item_id
             WHERE ump.nc_user = ?
               AND ump.access_level != 'none'
               AND m.is_enabled = 1",
            [$ncUser]
        )->fetch()['cnt'] ?? 0);

        if ($activeCount > 0) {
            return false;
        }

        $dashboardItem = $this->db->query(
            "SELECT id FROM menu_items
             WHERE LOWER(controller) = 'dashboard' AND is_enabled = 1
             ORDER BY id ASC LIMIT 1"
        )->fetch();

        if (!$dashboardItem) {
            return false;
        }

        $menuItemId = (int)$dashboardItem['id'];
        $existing = $this->db->query(
            "SELECT id FROM user_menu_permissions
             WHERE nc_user = ? AND menu_item_id = ? LIMIT 1",
            [$ncUser, $menuItemId]
        )->fetch();

        if ($existing) {
            $this->db->query(
                "UPDATE user_menu_permissions SET access_level = 'view' WHERE id = ?",
                [(int)$existing['id']]
            );
        } else {
            $this->db->query(
                "INSERT INTO user_menu_permissions (nc_user, menu_item_id, access_level)
                 VALUES (?, ?, 'view')",
                [$ncUser, $menuItemId]
            );
        }

        return true;
    }

    public function getAccessLevel(string $ncUser, int $menuItemId): string
    {
        $result = $this->db->query(
            "SELECT access_level FROM user_menu_permissions
             WHERE nc_user = ? AND menu_item_id = ?",
            [$ncUser, $menuItemId]
        )->fetch();

        return $result ? $result['access_level'] : 'none';
    }

    public function copyFromRole(string $ncUser, string $role): bool
    {
        $defaultPermissions = $this->getDefaultForRole($role);
        return $this->setUserPermissions($ncUser, $defaultPermissions);
    }

    public function getDefaultForRole(string $role): array
    {
        $menuModel = new MenuModel($this->db);
        $allItems = $menuModel->getAllItems();

        $permissions = [];

        foreach ($allItems as $item) {
            $controller = $item['controller'];

            if ($controller === null) {
                continue;
            }

            switch ($role) {
                case 'manager':
                    if (in_array($controller, ['adminUsers', 'adminMenu', 'adminPermissions', 'adminBackup', 'adminRestore'], true)) {
                        $permissions[$item['id']] = 'none';
                    } else {
                        $permissions[$item['id']] = 'edit';
                    }
                    break;

                case 'viewer':
                    if (in_array($controller, ['dashboard', 'movements', 'resources', 'reportWarehouse', 'reportMaterial', 'reportResource'], true)) {
                        $permissions[$item['id']] = 'view';
                    } else {
                        $permissions[$item['id']] = 'none';
                    }
                    break;

                case 'fuel':
                    if ($controller === 'simple') {
                        $permissions[$item['id']] = 'edit';
                    } else {
                        $permissions[$item['id']] = 'none';
                    }
                    break;

                default:
                    $permissions[$item['id']] = 'none';
            }
        }

        return $permissions;
    }

    public function getUsersByMenuItem(int $menuItemId): array
    {
        return $this->db->query(
            "SELECT nc_user, access_level FROM user_menu_permissions
             WHERE menu_item_id = ? AND access_level != 'none'
             ORDER BY nc_user ASC",
            [$menuItemId]
        )->fetchAll();
    }

    public function deleteUserPermissions(string $ncUser): bool
    {
        $this->db->query(
            "DELETE FROM user_menu_permissions WHERE nc_user = ?",
            [$ncUser]
        );
        return true;
    }

    public function countUsersByLevel(int $menuItemId, string $level): int
    {
        $result = $this->db->query(
            "SELECT COUNT(*) AS cnt FROM user_menu_permissions
             WHERE menu_item_id = ? AND access_level = ?",
            [$menuItemId, $level]
        )->fetch();

        return (int)$result['cnt'];
    }
}