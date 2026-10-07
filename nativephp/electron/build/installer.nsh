; Customizações NSIS do instalador do Dub Vulpes (fishDub) — ligadas ao
; electron-builder.mjs via nsis.include. O electron-builder chama estes
; macros quando definidos aqui:
;
;   licensePage   — substitui a página de licença padrão por DUAS páginas de
;                   aceite: Termo de Uso + Política (1/2) e GNU GPL-3.0 (2/2).
;                   Ordem do assistente: idioma → termos → GPL → pasta.
;   customInit    — limpa o legado fishDub 0.1.0 (registro/pasta/atalhos) e
;                   roda a 1ª passada de kill-app.ps1.
;   customCheckAppRunning — substitui o CHECK_APP_RUNNING padrão: roda o
;                   kill-app.ps1 de novo JÁ COM o $INSTDIR final (depois da
;                   página de diretório) e só então chama o check original —
;                   sem processo segurando arquivo, a cópia/extração não
;                   congela (o sintoma era a barra parada em ~40%, exatamente
;                   onde o instalador escreve o dub-volpes.exe de 209 MB).
;   customInstall — grava o LangId escolhido em resources/build/, que o
;                   Laravel lê na primeira execução (App\Support\InstallerLocale)
;                   para definir o idioma inicial da interface.
;   customUnInstall — em desinstalação REAL (sem --updated), apaga engines/
;                   via robocopy /MIR ANTES do RMDir /r $INSTDIR do template
;                   (detalhes no macro, adiante).
;
; Textos vivem nesta mesma pasta (terms_pt.txt, gpl_pt.txt, gpl_en.txt).
; NÃO renomear para license_*.txt / eula_*.txt: o electron-builder detecta
; esses prefixos e gera o macro `licensePage` dele, colidindo com o nosso
; ("macro named licensePage already exists"). Regenerar os textos com:
; .venv-fishdub/Scripts/python.exe scripts/build-installer-assets.py

!macro licensePage
  ; Página 1/2 — Termo de Uso + Política de Privacidade.
  ; Ainda só existe em pt (revisão jurídica pendente); todos os idiomas do
  ; instalador recebem o mesmo texto até as traduções serem validadas.
  LicenseLangString fishdubTerms 1046 "${PROJECT_DIR}\build\terms_pt.txt"
  LicenseLangString fishdubTerms 1033 "${PROJECT_DIR}\build\terms_pt.txt"
  LicenseLangString fishdubTerms 3082 "${PROJECT_DIR}\build\terms_pt.txt"
  LicenseLangString fishdubTerms 1036 "${PROJECT_DIR}\build\terms_pt.txt"
  LicenseLangString fishdubTerms 2052 "${PROJECT_DIR}\build\terms_pt.txt"
  !insertmacro MUI_PAGE_LICENSE "$(fishdubTerms)"

  ; Página 2/2 — GNU GPL-3.0. A pt-BR é a tradução não oficial do gnu.org
  ; (o texto legal válido é o inglês — os arquivos avisam isso).
  !insertmacro skipPageIfUpdated
  LicenseLangString fishdubGpl 1046 "${PROJECT_DIR}\build\gpl_pt.txt"
  LicenseLangString fishdubGpl 1033 "${PROJECT_DIR}\build\gpl_en.txt"
  LicenseLangString fishdubGpl 3082 "${PROJECT_DIR}\build\gpl_en.txt"
  LicenseLangString fishdubGpl 1036 "${PROJECT_DIR}\build\gpl_en.txt"
  LicenseLangString fishdubGpl 2052 "${PROJECT_DIR}\build\gpl_en.txt"
  !insertmacro MUI_PAGE_LICENSE "$(fishdubGpl)"
!macroend

!macro customInit
  ; Legado fishDub 0.1.0 (mesmo GUID de app): se o InstallLocation gravado no
  ; registro NÃO contém o APP_FILENAME atual, ele veio da instalação renomeada
  ; e envenena duas coisas — (1) o default da pasta de instalação vira
  ; "...\Programs\fishdub" (setInstallModePerUser copia InstallLocation para
  ; $INSTDIR) e (2) o uninstallOldVersion ExecWaita o desinstalador velho,
  ; que trava em arquivo bloqueado pelos processos órfãos do app antigo
  ; (barra congelada / diálogo "feche a janela", independente do diretório
  ; escolhido). Limpa os valores e reseta o $INSTDIR para o padrão do app.
  ReadRegStr $R0 HKCU "${INSTALL_REGISTRY_KEY}" InstallLocation
  ${If} $R0 != ""
    ${StrContains} $R1 "${APP_FILENAME}" $R0
    ${If} $R1 == ""
      DeleteRegValue HKCU "${INSTALL_REGISTRY_KEY}" InstallLocation
      DeleteRegValue HKCU "${INSTALL_REGISTRY_KEY}" ShortcutName
      DeleteRegValue HKCU "${INSTALL_REGISTRY_KEY}" KeepShortcuts
      DeleteRegKey /ifempty HKCU "Software\Microsoft\Windows\CurrentVersion\Uninstall\${UNINSTALL_APP_KEY}"
      ${If} $installMode == "CurrentUser"
        StrCpy $INSTDIR "$LOCALAPPDATA\Programs\${APP_FILENAME}"
      ${Else}
        StrCpy $INSTDIR "$PROGRAMFILES64\${APP_FILENAME}"
      ${EndIf}
    ${EndIf}
  ${EndIf}

  ; Sobras de processos (novo app + legado fishdub): dub-volpes.exe,
  ; fishdub.exe e php.exe sob as pastas de instalação ou sem caminho
  ; resolvível (zumbi elevado). O script só pede UAC se sobrar algo que o
  ; contexto comum não consiga matar.
  InitPluginsDir
  File /oname=$PLUGINSDIR\kill-app.ps1 "${PROJECT_DIR}\build\kill-app.ps1"
  nsExec::Exec `"$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File "$PLUGINSDIR\kill-app.ps1" -InstallDir "$INSTDIR" -LegacyDir "$LOCALAPPDATA\Programs\fishdub"`
  Pop $0
!macroend

!macro customHeader
  ; Definindo customCheckAppRunning, o template PULA `!include getProcessInfo.nsh`
  ; e `Var pid` (allowOnlyOneInstallerInstance.nsh:5-8) — a responsabilidade
  ; passa a ser nossa. Top-level de propósito: o arquivo define Functions,
  ; proibido expandir dentro de Function/Section.
  !include "getProcessInfo.nsh"
  Var pid
!macroend

!macro customCheckAppRunning
  ; Roda NO INÍCIO da seção de instalação, já com o $INSTDIR final escolhido
  ; pelo usuário. Mata os processos do app (com UAC se sobrar elevado) e, em
  ; seguida, roda o check original do electron-builder como rede de segurança:
  ; se ainda houver processo (ex.: UAC recusado), aparece o diálogo padrão
  ; "feche a janela" com Repetir/Cancelar. Sem processo segurando arquivo, a
  ; cópia/extração não congela mais no dub-volpes.exe (~40% da barra).
  InitPluginsDir
  File /oname=$PLUGINSDIR\kill-app.ps1 "${PROJECT_DIR}\build\kill-app.ps1"
  nsExec::Exec `"$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File "$PLUGINSDIR\kill-app.ps1" -InstallDir "$INSTDIR" -LegacyDir "$LOCALAPPDATA\Programs\fishdub"`
  Pop $0

  ; Check original do electron-builder como rede de segurança (GetProcessInfo
  ; e $pid vêm do customHeader acima, nos dois ramos — install/uninstall).
  !insertmacro IS_POWERSHELL_AVAILABLE
  !insertmacro _CHECK_APP_RUNNING
!macroend

!macro customInstall
  ; $LANGUAGE = LangId decimal do idioma escolhido no diálogo inicial
  CreateDirectory "$INSTDIR\resources\build"
  FileOpen $0 "$INSTDIR\resources\build\installer-language.txt" w
  ${If} $0 != ""
    FileWrite $0 $LANGUAGE
    FileClose $0
  ${EndIf}
!macroend

!macro customUnInstall
  ; Engines locais (Seed-VC, Fish Speech, OmniVoice) são criadas EM RUNTIME
  ; dentro de $INSTDIR\resources\build\app\engines: venvs Python com dezenas
  ; de milhares de arquivos pequenos e caminhos que passam de 260 chars
  ; (...\__pycache__\*.pyc). O RMDir /r $INSTDIR do electron-builder
  ; (uninstaller.nsh), que roda DEPOIS deste macro, apaga arquivo a arquivo:
  ; na venv a barra fica congelada em "Excluir o arquivo: ...\app\en…"
  ; parecendo loop (testado pelo dono no 0.2.2) e os caminhos ≥260 falham
  ; silenciosamente (sobraram 3 .pyc na máquina dele).
  ;
  ; Robocopy /MIR de um dir vazio apaga a árvore rapidamente e lida
  ; nativamente com caminhos longos; o RMDir final remove o dir raiz (curto).
  ; O nsExec é SÍNCRONO: durante a deleção a janela não responde ( barra
  ; parada) — por isso um DetailPrint POR ENGINE (1/3, 2/3, 3/3): o texto
  ; muda e o usuário sabe que não travou (o dono fechou no meio achando
  ; que tinha congelado).
  ;
  ; GUARDA --updated: no upgrade o uninstaller roda com --updated e o
  ; template move a árvore inteira via atomicRMDir (engines já não
  ; sobrevivem a upgrade hoje — limitação registrada na T7). A detecção usa
  ; GetOptions com "--updated" (installUtil.nsh:206 passa exatamente esse
  ; flag; o algoritmo do FileFunc casa o 1º "-" como delimitador e o resto
  ; como nome — mesmo padrão do ${GetOptions} "/S" no un.onInit).
  Push $R0
  Push $R1
  Push $0

  ${GetParameters} $R0
  ${GetOptions} $R0 "--updated" $R1
  ${If} ${Errors}
    InitPluginsDir
    CreateDirectory "$PLUGINSDIR\fishdub-empty"

    !insertmacro fishdubWipeEngine "Seed-VC"        "1/3" "seed-vc"
    !insertmacro fishdubWipeEngine "Fish Speech"    "2/3" "fish-speech"
    !insertmacro fishdubWipeEngine "OmniVoice"      "3/3" "omnivoice"

    RMDir "$INSTDIR\resources\build\app\engines"
    RMDir "$PLUGINSDIR\fishdub-empty"
  ${EndIf}

  Pop $0
  Pop $R1
  Pop $R0
!macroend

!macro fishdubWipeEngine LABEL STEP DIR
  DetailPrint "Removendo motores locais (${STEP} — ${LABEL})… a janela fica sem responder durante a remoção; pode levar alguns minutos."
  nsExec::Exec `"$WINDIR\System32\Robocopy.exe" "$PLUGINSDIR\fishdub-empty" "$INSTDIR\resources\build\app\engines\${DIR}" /MIR /MT:8 /NFL /NDL /NJH /NJS /NP /R:0 /W:0`
  Pop $0 ; códigos 0–7 = ok (ex.: 2 = extras removidos); falhas maiores
         ; caem no RMDir /r $INSTDIR do template como rede de segurança
  RMDir "$INSTDIR\resources\build\app\engines\${DIR}"
!macroend
