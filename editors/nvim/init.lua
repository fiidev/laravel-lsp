-- Laravel LSP for Neovim (built-in LSP, no plugin needed).
-- Copy into your init.lua, or require() it from there.

local server = {
  'php',
  '/home/fiidev/Documents/Default Project/laravel-lsp/bin/laravel-lsp',
}

local function start()
  local root = vim.fs.root(0, { 'artisan', 'composer.json' })
  if not root then
    return
  end
  vim.lsp.start({
    name = 'laravel-lsp',
    cmd = server,
    root_dir = root,
  })
end

vim.api.nvim_create_autocmd('FileType', {
  pattern = 'php',
  callback = start,
})
