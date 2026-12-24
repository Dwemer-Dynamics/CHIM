{ Read-only. For every master NPC_ record with a name (winning override values), dumps the facts an Oghma NPC article is
  generated from, one JSON object per line: identity, flags, race/class/voice names, factions with rank titles, where it
  is placed (cell and location), cells it owns, relationship records (RELA) and the named quests that reference it.
  Writes nothing to any plugin. The output goes to npc_facts.jsonl beside the xEdit executable. }
unit DumpNpcFacts;

var
  lines: TStringList;

function J(s: string): string;
begin
  Result := StringReplace(s, '\', '\', [rfReplaceAll]);
  Result := StringReplace(Result, '"', '\"', [rfReplaceAll]);
  Result := StringReplace(Result, #9, ' ', [rfReplaceAll]);
  Result := StringReplace(Result, #13, ' ', [rfReplaceAll]);
  Result := StringReplace(Result, #10, ' ', [rfReplaceAll]);
  Result := '"' + Result + '"';
end;

function NameOf(e: IInterface): string;
begin
  Result := '';
  if not Assigned(e) then Exit;
  e := WinningOverride(e);
  Result := GetElementEditValues(e, 'FULL');
  if Result = '' then Result := EditorID(e);
end;

function CellLabel(cell: IInterface): string;
var
  loc: IInterface;
begin
  Result := '';
  if not Assigned(cell) then Exit;
  cell := WinningOverride(cell);
  Result := GetElementEditValues(cell, 'FULL');
  if Result = '' then Result := EditorID(cell);
  loc := LinksTo(ElementByPath(cell, 'XLCN'));
  if Assigned(loc) then Result := Result + ' @ ' + NameOf(loc);
end;

function Initialize: integer;
begin
  lines := TStringList.Create;
  Result := 0;
end;

function Process(e: IInterface): integer;
begin
  Result := 0;
end;

function Finalize: integer;
var
  fi, gi, i, k: integer;
  f, grp, rec, w, facs, fe, fac, rankRec, r, cell, other, loc: IInterface;
  sig, facJson, placed, owned, rela, quests, rank, title, s: string;
begin
  for fi := 0 to FileCount - 1 do begin
    f := FileByIndex(fi);
    grp := GroupBySignature(f, 'NPC_');
    for gi := 0 to ElementCount(grp) - 1 do begin
      rec := ElementByIndex(grp, gi);
      if Signature(rec) <> 'NPC_' then Continue;
      if not IsMaster(rec) then Continue;
      w := WinningOverride(rec);
      if GetElementEditValues(w, 'FULL') = '' then Continue;

      facJson := '';
      facs := ElementByName(w, 'Factions');
      for i := 0 to ElementCount(facs) - 1 do begin
        fe := ElementByIndex(facs, i);
        fac := LinksTo(ElementByName(fe, 'Faction'));
        if not Assigned(fac) then Continue;
        rank := GetElementEditValues(fe, 'Rank');
        title := '';
        rankRec := ElementByName(WinningOverride(fac), 'Ranks');
        for k := 0 to ElementCount(rankRec) - 1 do
          if GetElementEditValues(ElementByIndex(rankRec, k), 'RNAM') = rank then
            title := GetElementEditValues(ElementByIndex(rankRec, k), 'MNAM');
        if facJson <> '' then facJson := facJson + ',';
        facJson := facJson + '{"edid":' + J(EditorID(fac)) + ',"name":' + J(GetElementEditValues(WinningOverride(fac), 'FULL'))
          + ',"rank":' + J(rank) + ',"title":' + J(title) + '}';
      end;

      placed := ''; owned := ''; rela := ''; quests := '';
      for i := 0 to ReferencedByCount(rec) - 1 do begin
        r := ReferencedByIndex(rec, i);
        sig := Signature(r);
        if sig = 'ACHR' then begin
          cell := ChildrenOf(GetContainer(r));
          s := CellLabel(cell);
          loc := LinksTo(ElementByPath(r, 'XLCN'));
          if Assigned(loc) then s := s + ' @ ' + NameOf(loc);
          if placed <> '' then placed := placed + ',';
          placed := placed + J(s);
        end else if sig = 'CELL' then begin
          if owned <> '' then owned := owned + ',';
          owned := owned + J(CellLabel(r));
        end else if sig = 'RELA' then begin
          other := LinksTo(ElementByPath(r, 'DATA\Parent'));
          if Assigned(other) and (FormID(MasterOrSelf(other)) = FormID(rec)) then
            other := LinksTo(ElementByPath(r, 'DATA\Child'));
          if rela <> '' then rela := rela + ',';
          rela := rela + '{"other":' + J(NameOf(other)) + ',"rank":' + J(GetElementEditValues(r, 'DATA\Rank'))
            + ',"association":' + J(NameOf(LinksTo(ElementByPath(r, 'DATA\Association Type')))) + '}';
        end else if sig = 'QUST' then begin
          s := GetElementEditValues(WinningOverride(r), 'FULL');
          if s <> '' then begin
            if quests <> '' then quests := quests + ',';
            quests := quests + '{"edid":' + J(EditorID(r)) + ',"name":' + J(s) + '}';
          end;
        end;
      end;

      if GetIsESL(f) then s := IntToHex(FormID(rec) and $00000FFF, 8) else s := IntToHex(FormID(rec) and $00FFFFFF, 8);
      lines.Add('{"formid":' + J(s) + ',"plugin":' + J(GetFileName(GetFile(rec)))
        + ',"edid":' + J(EditorID(rec)) + ',"name":' + J(GetElementEditValues(w, 'FULL')) + ',"short":' + J(GetElementEditValues(w, 'SHRT'))
        + ',"flags":' + J(GetElementEditValues(w, 'ACBS\Flags'))
        + ',"race":' + J(EditorID(LinksTo(ElementByPath(w, 'RNAM')))) + ',"race_name":' + J(NameOf(LinksTo(ElementByPath(w, 'RNAM'))))
        + ',"class":' + J(NameOf(LinksTo(ElementByPath(w, 'CNAM')))) + ',"voice":' + J(EditorID(LinksTo(ElementByPath(w, 'VTCK'))))
        + ',"factions":[' + facJson + '],"placed":[' + placed + '],"owns":[' + owned + '],"relationships":[' + rela
        + '],"quests":[' + quests + ']}');
    end;
  end;
  lines.SaveToFile(ProgramPath + 'npc_facts.jsonl');
  AddMessage('DUMP lines=' + IntToStr(lines.Count));
  lines.Free;
  Result := 0;
end;

end.
